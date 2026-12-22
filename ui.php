<?php
// ฟังก์ชันแสดงผลที่ใช้ร่วมกันหลายหน้า

const THAI_MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];

function thaiMonth($date) {
    $time = strtotime(strlen($date) === 7 ? "$date-01" : $date);
    return THAI_MONTHS[(int)date('n', $time) - 1] . ' ' . date('Y', $time);
}

function thaiDate($date) {
    return date('j', strtotime($date)) . ' ' . thaiMonth($date);
}

function baht($amount) {
    return number_format((float)$amount, 2);
}

function units($amount) {
    return rtrim(rtrim(number_format((float)$amount, 2), '0'), '.');
}

function billBadge($status) {
    $badges = ['Unpaid' => ['unpaid', 'ค้างชำระ'], 'Pending' => ['pending', 'รอดำเนินการ'], 'Paid' => ['paid', 'ชำระแล้ว']];
    [$class, $label] = $badges[$status];
    return "<span class=\"badge badge-$class\">$label</span>";
}

// ---------- บัญชีธนาคารของเจ้าของหอพัก ----------
const BANKS = ['กสิกรไทย', 'ไทยพาณิชย์', 'กรุงเทพ', 'กรุงไทย', 'กรุงศรีอยุธยา', 'ทหารไทยธนชาต (ttb)', 'ออมสิน', 'ธ.ก.ส.', 'อาคารสงเคราะห์', 'ยูโอบี', 'ซีไอเอ็มบี ไทย', 'เกียรตินาคินภัทร', 'แลนด์ แอนด์ เฮ้าส์', 'ทิสโก้', 'ไอซีบีซี (ไทย)', 'อิสลามแห่งประเทศไทย'];

// เก็บเฉพาะตัวเลข แสดงแบบมีขีดเมื่อครบ 10 หลัก เช่น 123-4-56789-0
function bankAccountText($number) {
    return preg_replace('/^(\d{3})(\d)(\d{5})(\d)$/', '$1-$2-$3-$4', (string)$number);
}

// ---------- บิล ----------
// คิดค่าปรับของบิลที่เลยกำหนดและยังไม่ส่งสลิป เรียกซ้ำกี่ครั้งก็ได้ยอดเท่าเดิม
function updateLateFees($pdo) {
    $today = date('Y-m-d');
    $fee = "(IF(LateFeeDaily, DATEDIFF('$today', DueDate), 1) * LateFeeRate)";
    $pdo->exec("UPDATE bills SET TotalAmount = TotalAmount - LateFee + $fee, LateFee = $fee WHERE Status = 'Unpaid' AND DueDate < '$today' AND LateFee <> $fee");
}

function otherFees($bill) {
    return json_decode($bill['OtherFeeItems'] ?? '', true) ?: [];
}

// รายการในบิล [ชื่อ, คำอธิบาย, ยอด] ใช้ทั้งหน้าบิลและ PDF
function billLines($b) {
    $usage = fn($kind) => units($b[$kind . 'Unit']) . ' หน่วย × ' . units($b[$kind . 'Rate']) . ' บาท';
    $lines = [
        ['ค่าเช่าห้อง', '', (float)$b['RoomRent']],
        ['ค่าน้ำ', $usage('Water'), $b['WaterUnit'] * $b['WaterRate']],
        ['ค่าไฟ', $usage('Electric'), $b['ElectricUnit'] * $b['ElectricRate']],
    ];
    $extras = [['ค่าส่วนกลาง', '', $b['CommonFee']], ['ค่าอินเทอร์เน็ต', '', $b['InternetFee']]];
    foreach (otherFees($b) as $fee) $extras[] = [$fee['name'], '', $fee['amount']];
    $extras[] = ['ค่าปรับ/ยอดค้างชำระ', '', $b['Penalty']];
    $extras[] = ['ค่าปรับชำระล่าช้า', $b['LateFeeDaily'] && $b['LateFeeRate'] > 0 ? units($b['LateFee'] / $b['LateFeeRate']) . ' วัน × ' . units($b['LateFeeRate']) . ' บาท' : '', $b['LateFee']];
    foreach ($extras as $line) if ((float)$line[2] != 0) $lines[] = $line;
    return $lines;
}

function isOverdue($b) {
    return $b['Status'] === 'Unpaid' && $b['DueDate'] && $b['DueDate'] < date('Y-m-d');
}

function dueText($b) {
    if (!$b['DueDate']) return ''; // บิลที่ออกก่อนมีระบบวันครบกำหนด
    $text = 'ครบกำหนด ' . thaiDate($b['DueDate']);
    if ($b['Status'] !== 'Unpaid') return $text;
    $days = (int)round((strtotime($b['DueDate']) - strtotime(date('Y-m-d'))) / 86400);
    return $text . ($days < 0 ? ' (เกินมาแล้ว ' . -$days . ' วัน)' : ($days === 0 ? ' (วันนี้)' : " (อีก $days วัน)"));
}

function lateFeeText($b) {
    if (!$b['DueDate'] || $b['LateFeeRate'] <= 0) return '';
    return 'ชำระหลังวันครบกำหนด มีค่าปรับ' . ($b['LateFeeDaily'] ? 'วันละ ' : ' ') . units($b['LateFeeRate']) . ' บาท';
}

// วันครบกำหนดถัดไปหลังวันออกบิล
function nextDueDate($issueDate, $dueDay) {
    $due = substr($issueDate, 0, 8) . sprintf('%02d', $dueDay);
    return $due > $issueDate ? $due : date('Y-m-d', strtotime("$due +1 month"));
}

// ครอบฟอร์ม: เพิ่งบันทึกสำเร็จจะพับเหลือปุ่มเปิดใหม่ ไม่งั้นเปิดไว้ตามปกติ (ปิดท้ายด้วย </details>)
function formFold($saved, $label) {
    echo '<details class="form-fold"' . ($saved ? '' : ' open') . '><summary class="btn-primary">+ ' . htmlspecialchars($label) . '</summary>';
}

function isDate($value) {
    $date = is_string($value) ? DateTime::createFromFormat('!Y-m-d', $value) : false;
    return $date && $date->format('Y-m-d') === $value && $value >= '2000-01-01';
}

// แปลงจำนวนเงินจากฟอร์ม คืน null ถ้าไม่ใช่ตัวเลขตั้งแต่ 0 ขึ้นไป
function moneyInput($value) {
    if ($value === '' || $value === null) return 0.0;
    return is_numeric($value) && $value >= 0 && $value <= 1000000 ? round((float)$value, 2) : null;
}

function meterTable($meterHistory, $emptyText, $editUrl = null) {
    if (empty($meterHistory)) {
        echo "<div class=\"empty\"><strong>ยังไม่มีประวัติมิเตอร์</strong>$emptyText</div>";
        return;
    }
    ?>
    <div class="table-responsive">
        <table class="meter-table">
            <thead>
                <tr><th>วันที่จด</th><th>💧 น้ำ (เลขก่อน → ปัจจุบัน)</th><th>⚡ ไฟ (เลขก่อน → ปัจจุบัน)</th><?php if ($editUrl): ?><th>จัดการ</th><?php endif; ?></tr>
            </thead>
            <tbody>
                <?php foreach ($meterHistory as $m): ?>
                <tr>
                    <td><?= thaiDate($m['ReadingDate']) ?></td>
                    <td data-label="💧 น้ำ"><span class="range"><?= units($m['PrevWater']) ?> → <?= units($m['CurrWater']) ?></span> <span class="used water"><?= units($m['WaterUsed']) ?> หน่วย</span></td>
                    <td data-label="⚡ ไฟ"><span class="range"><?= units($m['PrevElectric']) ?> → <?= units($m['CurrElectric']) ?></span> <span class="used electric"><?= units($m['ElectricUsed']) ?> หน่วย</span></td>
                    <?php if ($editUrl): ?><td><a href="<?= htmlspecialchars($editUrl . '&edit=' . (int)$m['ReadingID']) ?>" class="btn-action btn-edit">แก้ไข</a></td><?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

// ---------- สัญญาเช่า ----------
const CONTRACT_WARN_DAYS = 30; // เตือนล่วงหน้าก่อนสัญญาหมดกี่วัน

function contractError($start, $end) {
    if ($start === '' && $end === '') return ''; // ไม่กรอกเลยก็ได้
    if ($start === '' || $end === '') return 'กรุณากรอกวันเริ่มและวันสิ้นสุดสัญญาให้ครบ';
    foreach ([$start, $end] as $date) {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) return 'วันที่ของสัญญาไม่ถูกต้อง';
    }
    return $end > $start ? '' : 'วันสิ้นสุดสัญญาต้องอยู่หลังวันเริ่มสัญญา';
}

function saveContract($pdo, $userId, $start, $end) {
    if ($start === '') {
        $pdo->prepare("DELETE FROM rental_contracts WHERE UserID = ?")->execute([$userId]);
        return;
    }
    // เปลี่ยนวันสัญญาแล้ว ลายเซ็นผู้เช่าของวันเดิมใช้ไม่ได้ ต้องเซ็นใหม่
    $pdo->prepare("INSERT INTO rental_contracts (UserID, StartDate, EndDate) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE
        TenantSignature = IF(StartDate = VALUES(StartDate) AND EndDate = VALUES(EndDate), TenantSignature, NULL),
        TenantSignedAt = IF(StartDate = VALUES(StartDate) AND EndDate = VALUES(EndDate), TenantSignedAt, NULL),
        SignedText = IF(StartDate = VALUES(StartDate) AND EndDate = VALUES(EndDate), SignedText, NULL),
        DraftText = IF(StartDate = VALUES(StartDate) AND EndDate = VALUES(EndDate), DraftText, NULL),
        DraftHash = IF(StartDate = VALUES(StartDate) AND EndDate = VALUES(EndDate), DraftHash, NULL),
        StartDate = VALUES(StartDate), EndDate = VALUES(EndDate)")
        ->execute([$userId, $start, $end]);
}

// สัญญาที่ส่งไฟล์ให้ผู้เช่าแล้ว พร้อมเลขไฟล์ล่าสุด ถ้ายังไม่ส่งฉบับของวันที่นี้คืน false
function sentContract($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT c.*, d.DocumentID, d.ContractText FROM rental_contracts c JOIN documents d ON d.UserID = c.UserID AND d.DocType = ? AND d.UploadedAt >= c.UpdatedAt WHERE c.UserID = ? ORDER BY d.DocumentID DESC LIMIT 1");
    $stmt->execute([DOC_TYPES[0], $userId]);
    return $stmt->fetch();
}

// ---------- ลายเซ็น (เก็บเป็นรูป PNG แบบ data URI) ----------
function isSignature($value) {
    $prefix = 'data:image/png;base64,';
    if (!is_string($value) || strlen($value) > 400000 || strncmp($value, $prefix, strlen($prefix))) return false;
    $bytes = base64_decode(substr($value, strlen($prefix)), true);
    $size = $bytes ? @getimagesizefromstring($bytes) : false;
    return $size && $size[2] === IMAGETYPE_PNG && $size[0] <= 1000 && $size[1] <= 500;
}

function draftFile($userId) {
    return 'draft-' . (int)$userId . '.pdf'; // ร่างสัญญาที่ยืนยันแล้วแต่ยังไม่ส่ง
}

function signatureReply($error = '') {
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['error' => $error], JSON_UNESCAPED_UNICODE));
}

// กล่องเซ็นชื่อ เปิดด้วยปุ่มที่มี data-sign-open ตัววาดอยู่ใน app.js
function signaturePad($title, $note, $fields = []) {
    ?>
    <dialog class="ask sign-box" id="sign_box" aria-labelledby="sign_title">
        <form method="POST" class="ask-body">
            <h2 id="sign_title"><?= htmlspecialchars($title) ?></h2>
            <p><?= htmlspecialchars($note) ?></p>
            <?php foreach ($fields as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= htmlspecialchars($value) ?>"><?php endforeach; ?>
            <canvas width="900" height="390" aria-label="พื้นที่เซ็นชื่อ"></canvas>
            <p class="sign-error" role="alert"></p>
            <button type="button" class="btn-action btn-manage" data-sign-clear>ล้างแล้วเซ็นใหม่</button>
            <div class="ask-buttons">
                <button type="button" class="btn-secondary" data-sign-close>ยกเลิก</button>
                <button type="submit" class="btn-primary">ใช้ลายเซ็นนี้</button>
            </div>
        </form>
    </dialog>
    <?php
}

// ป้ายเตือนเมื่อสัญญาใกล้หมดหรือหมดแล้ว
function contractBadge($end) {
    if (!$end) return '';
    $days = (int)(new DateTime('today'))->diff(new DateTime($end))->format('%r%a');
    if ($days < 0) return '<span class="badge badge-unpaid">หมดสัญญาแล้ว</span>';
    if ($days === 0) return '<span class="badge badge-unpaid">หมดสัญญาวันนี้</span>';
    return $days <= CONTRACT_WARN_DAYS ? "<span class=\"badge status-doing\">เหลือ $days วัน</span>" : '';
}

function contractFields($start, $end) {
    ?>
    <div class="form-grid">
        <div class="form-group">
            <label class="form-label" for="contract_start">วันเริ่มสัญญา</label>
            <input type="date" name="contract_start" id="contract_start" class="form-input" value="<?= htmlspecialchars($start) ?>">
        </div>
        <div class="form-group">
            <label class="form-label" for="contract_end">วันสิ้นสุดสัญญา</label>
            <input type="date" name="contract_end" id="contract_end" class="form-input" value="<?= htmlspecialchars($end) ?>">
        </div>
    </div>
    <div class="form-group btn-row">
        <button type="button" class="btn-action btn-manage" data-months="6">สัญญา 6 เดือน</button>
        <button type="button" class="btn-action btn-manage" data-months="12">สัญญา 1 ปี</button>
    </div>
    <script>
        (() => {
            const start = document.getElementById('contract_start'), end = document.getElementById('contract_end');
            const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            function check() {
                start.required = end.required = !!(start.value || end.value);
                end.setCustomValidity(start.value && end.value && end.value <= start.value ? 'วันสิ้นสุดสัญญาต้องอยู่หลังวันเริ่มสัญญา' : '');
            }
            // ครบกำหนดวันก่อนหน้า เช่น 1 ม.ค. สัญญา 1 ปี สิ้นสุด 31 ธ.ค.
            document.querySelectorAll('[data-months]').forEach(button => button.addEventListener('click', () => {
                if (!start.value) start.value = iso(new Date());
                const [y, m, d] = start.value.split('-').map(Number);
                const month = m - 1 + Number(button.dataset.months);
                const lastDay = new Date(y, month + 1, 0).getDate();
                end.value = iso(d > lastDay ? new Date(y, month, lastDay) : new Date(y, month, d - 1));
                check();
            }));
            start.addEventListener('input', check);
            end.addEventListener('input', check);
            check();
        })();
    </script>
    <?php
}

// ---------- เอกสาร PDF ----------
const DOC_TYPES = ['สัญญาเช่า', 'สำเนาบัตรประชาชน', 'เอกสารอื่นๆ'];
const DOC_DIR = __DIR__ . '/uploads/documents/';
const MAX_DOC_BYTES = 10 * 1024 * 1024;

function documentError($file, $type) {
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['size'] > MAX_DOC_BYTES) return 'ไฟล์มีขนาดใหญ่เกิน 10 MB';
    if ($file['error'] !== UPLOAD_ERR_OK) return 'อัปโหลดไฟล์ไม่สำเร็จ กรุณาลองใหม่';
    if (!in_array($type, DOC_TYPES, true)) return 'ประเภทเอกสารไม่ถูกต้อง';
    // ตรวจจากเนื้อไฟล์จริง ไม่เชื่อนามสกุลไฟล์
    return (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) === 'application/pdf' ? '' : 'อนุญาตให้อัปโหลดเฉพาะไฟล์ PDF เท่านั้น';
}

// ย้ายไฟล์เข้าที่เก็บและบันทึกลงฐานข้อมูล คืนที่อยู่ไฟล์ไว้ลบทิ้งถ้าขั้นตอนถัดไปพลาด
function saveDocument($pdo, $userId, $type, $file, $contractText = null) {
    $fileName = bin2hex(random_bytes(16)) . '.pdf';
    if (!move_uploaded_file($file['tmp_name'], DOC_DIR . $fileName)) throw new RuntimeException('เก็บไฟล์ไม่สำเร็จ');
    try {
        $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($file['name'], 'UTF-8')), -200, null, 'UTF-8');
        $pdo->prepare("INSERT INTO documents (UserID, DocType, OriginalName, FileName, FileSize, ContractText) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$userId, $type, $name, $fileName, $file['size'], $contractText]);
    } catch (Exception $e) {
        unlink(DOC_DIR . $fileName);
        throw $e;
    }
    return DOC_DIR . $fileName;
}

function deleteDocumentFiles($fileNames) {
    foreach ($fileNames as $fileName) {
        $path = DOC_DIR . basename($fileName);
        if (is_file($path)) unlink($path);
    }
}

function fileSizeText($bytes) {
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
}

// รายการเอกสาร ใช้ทั้งหน้าแอดมิน (ลบได้) และหน้าผู้เช่า
function documentList($documents, $canDelete = false) {
    ?>
    <ul class="doc-list">
        <?php foreach ($documents as $d): $id = (int)$d['DocumentID']; ?>
        <li class="doc-row">
            <span class="doc-icon" aria-hidden="true">📄</span>
            <div class="doc-info">
                <strong><?= isset($d['Username']) ? 'ห้อง ' . htmlspecialchars($d['Username']) . ' · ' : '' ?><?= htmlspecialchars($d['DocType']) ?></strong>
                <span class="doc-name"><?= htmlspecialchars($d['OriginalName']) ?></span>
                <small>ส่งเมื่อ <?= thaiDate($d['UploadedAt']) ?> · <?= fileSizeText($d['FileSize']) ?><?php if ($canDelete): ?> · <?php if (!$d['EndDate']): ?>เก็บไว้จนกว่าจะลบ (ยังไม่กำหนดสัญญา)<?php elseif ($d['EndDate'] < date('Y-m-d')): ?><b class="doc-expired">ครบกำหนดเก็บแล้วเมื่อ <?= thaiDate($d['EndDate']) ?></b><?php else: ?>เก็บถึง <?= thaiDate($d['EndDate']) ?><?php endif; ?><?php endif; ?></small>
            </div>
            <div class="doc-actions">
                <a href="document_file.php?id=<?= $id ?>" target="_blank" class="btn-action btn-manage">เปิดดู</a>
                <a href="document_file.php?id=<?= $id ?>&download=1" class="btn-action btn-manage">ดาวน์โหลด</a>
                <?php if ($canDelete): ?>
                <form method="POST" data-confirm="ลบเอกสารนี้ถาวรใช่ไหม?&#10;ผู้เช่าจะเปิดดูไม่ได้อีก">
                    <button type="submit" name="delete_doc" value="<?= $id ?>" class="btn-action btn-delete">ลบ</button>
                </form>
                <?php endif; ?>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php
}

// ---------- แจ้งซ่อม ----------
const REPAIR_STATUS = [
    'New' => ['new', 'แจ้งเรื่องใหม่'],
    'Doing' => ['doing', 'กำลังดำเนินการ'],
    'Done' => ['done', 'ซ่อมเสร็จแล้ว'],
    'Cancelled' => ['cancelled', 'ยกเลิกคำร้อง'],
];
// สถานะใหม่ => สถานะเดิมที่เปลี่ยนมาได้
const REPAIR_STEPS = ['Doing' => ['New', 'Done', 'Cancelled'], 'Done' => ['Doing'], 'Cancelled' => ['New', 'Doing']];
const MAX_REPAIR_LENGTH = 1000;

function repairIsOpen($status) {
    return $status === 'New' || $status === 'Doing';
}

// ผู้เช่าเซ็นสัญญาแล้ว แต่เจ้าของหอยังไม่ได้ส่งฉบับที่ลายเซ็นครบกลับไป (ใช้กับ rental_contracts c)
const SIGN_WAITING = "c.TenantSignature IS NOT NULL AND NOT EXISTS (SELECT 1 FROM documents d WHERE d.UserID = c.UserID AND d.DocType = 'สัญญาเช่า' AND d.UploadedAt > c.TenantSignedAt)";

// จุดแดงบนเมนู ใส่จำนวนเรื่องที่ค้าง หรือ '!' ถ้าไม่มีจำนวน
function redDot($count) {
    if (!$count) return '';
    $text = $count === '!' ? '!' : ($count > 99 ? '99+' : (int)$count);
    return '<span class="count-dot" role="img" aria-label="' . ($count === '!' ? 'มีเรื่องที่ควรดู' : "มี $text เรื่องค้าง") . "\">$text</span>";
}

// จำนวนเรื่องค้างนำหน้าชื่อแท็บ เช่น (3) แดชบอร์ด
function titleCount($count) {
    return $count ? '(' . ($count > 99 ? '99+' : (int)$count) . ') ' : '';
}

function waitingSigns($pdo, $branchId) {
    $stmt = $pdo->prepare("SELECT c.UserID FROM rental_contracts c JOIN users u ON u.UserID = c.UserID WHERE u.BranchID = ? AND " . SIGN_WAITING);
    $stmt->execute([$branchId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

// จำนวนเรื่องที่ยังไม่ปิดของแต่ละคนในสาขา [UserID => จำนวน]
function openRepairs($pdo, $branchId) {
    $stmt = $pdo->prepare("SELECT UserID, COUNT(*) FROM repair_requests WHERE BranchID = ? AND UserID IS NOT NULL AND Status IN ('New', 'Doing') GROUP BY UserID");
    $stmt->execute([$branchId]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

const REPAIR_TYPES = ['ประปา', 'ไฟฟ้า', 'แอร์และเครื่องใช้ไฟฟ้า', 'ประตู หน้าต่าง กุญแจ', 'เฟอร์นิเจอร์', 'อินเทอร์เน็ต', 'อื่นๆ'];
const REPAIR_DIR = __DIR__ . '/uploads/repairs/';
const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

// บันทึกเรื่องแจ้งซ่อมจากฟอร์ม repairFields() คืนข้อความผิดพลาด หรือค่าว่างถ้าสำเร็จ
function saveRepair($pdo, $userId) {
    $type = $_POST['category'] ?? '';
    $detail = trim(str_replace("\r\n", "\n", $_POST['detail'] ?? ''));
    $file = $_FILES['photo'] ?? null;
    $extension = null;

    if (!in_array($type, REPAIR_TYPES, true)) return 'กรุณาเลือกประเภทปัญหา';
    if ($detail === '') return 'กรุณากรอกรายละเอียดปัญหา';
    if (mb_strlen($detail, 'UTF-8') > MAX_REPAIR_LENGTH) return 'รายละเอียดยาวเกิน ' . MAX_REPAIR_LENGTH . ' ตัวอักษร';
    if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['size'] > MAX_IMAGE_BYTES) return 'รูปมีขนาดใหญ่เกิน 5 MB';
        if ($file['error'] !== UPLOAD_ERR_OK) return 'อัปโหลดรูปไม่สำเร็จ กรุณาลองใหม่';
        // ตรวจจากเนื้อไฟล์จริง ไม่เชื่อนามสกุลไฟล์
        $extension = IMAGE_TYPES[(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name'])] ?? null;
        if (!$extension || !@getimagesize($file['tmp_name'])) return 'รองรับเฉพาะรูป JPG, PNG หรือ WEBP';
    }

    $image = $extension ? bin2hex(random_bytes(16)) . '.' . $extension : null;
    if ($image && !move_uploaded_file($file['tmp_name'], REPAIR_DIR . $image)) return 'เก็บรูปไม่สำเร็จ กรุณาลองใหม่';
    $saved = false;
    try {
        $stmt = $pdo->prepare("INSERT INTO repair_requests (BranchID, UserID, RoomName, Category, Detail, ImageFile) SELECT BranchID, UserID, Username, ?, ?, ? FROM users WHERE UserID = ? AND BranchID IS NOT NULL");
        $stmt->execute([$type, $detail, $image, $userId]);
        $saved = $stmt->rowCount() > 0;
    } finally {
        if ($image && !$saved) unlink(REPAIR_DIR . $image);
    }
    return $saved ? '' : 'บัญชีนี้ยังไม่ได้อยู่ในสาขาใด กรุณาติดต่อหอพัก';
}

function repairFields($placeholder) {
    ?>
    <div class="form-group">
        <label class="form-label" for="category">ประเภทปัญหา</label>
        <select name="category" id="category" class="form-input" required>
            <option value="">-- เลือกประเภท --</option>
            <?php foreach (REPAIR_TYPES as $type): ?><option <?= ($_POST['category'] ?? '') === $type ? 'selected' : '' ?>><?= $type ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="detail">รายละเอียดปัญหา</label>
        <textarea name="detail" id="detail" class="form-input" rows="3" maxlength="<?= MAX_REPAIR_LENGTH ?>" placeholder="<?= $placeholder ?>" required><?= htmlspecialchars($_POST['detail'] ?? '') ?></textarea>
    </div>
    <div class="form-group">
        <label class="form-label" for="photo">รูปภาพ (ถ้ามี) JPG, PNG หรือ WEBP ไม่เกิน 5 MB</label>
        <input type="file" name="photo" id="photo" class="form-input" accept="image/jpeg,image/png,image/webp">
        <script>document.getElementById('photo').addEventListener('change', e => { const file = e.target.files[0]; e.target.setCustomValidity(file && file.size > <?= MAX_IMAGE_BYTES ?> ? 'รูปมีขนาดใหญ่เกิน 5 MB' : ''); e.target.reportValidity(); });</script>
    </div>
    <?php
}

// รายการแจ้งซ่อม ใช้ทั้งหน้าแอดมิน (เปลี่ยนสถานะได้) และหน้าผู้เช่า (ยกเลิกได้ก่อนรับเรื่อง)
function repairList($repairs, $forAdmin = false) {
    $buttons = [
        'New' => [['Doing', 'รับเรื่อง', 'btn-manage'], ['Cancelled', 'ยกเลิก', 'btn-delete']],
        'Doing' => [['Done', 'ซ่อมเสร็จแล้ว', 'btn-manage'], ['Cancelled', 'ยกเลิก', 'btn-delete']],
        'Done' => [['Doing', 'เปิดเรื่องอีกครั้ง', 'btn-edit']],
        'Cancelled' => [['Doing', 'เปิดเรื่องอีกครั้ง', 'btn-edit']],
    ];
    ?>
    <ul class="doc-list">
        <?php foreach ($repairs as $r):
            [$class, $label] = REPAIR_STATUS[$r['Status']];
            $actions = $forAdmin ? $buttons[$r['Status']] : ($r['Status'] === 'New' ? [['Cancelled', 'ยกเลิกคำร้อง', 'btn-delete']] : []);
        ?>
        <li class="doc-row">
            <span class="doc-icon" aria-hidden="true">🔧</span>
            <div class="doc-info">
                <div class="repair-head"><strong><?= $forAdmin ? 'ห้อง ' . htmlspecialchars($r['RoomName']) . ' · ' : '' ?><?= htmlspecialchars($r['Category']) ?></strong><span class="badge status-<?= $class ?>"><?= $label ?></span></div>
                <span class="repair-detail"><?= htmlspecialchars($r['Detail']) ?></span>
                <?php if ($r['ImageFile']): ?><a class="repair-photo" href="repair_image.php?id=<?= (int)$r['RepairID'] ?>" target="_blank"><img src="repair_image.php?id=<?= (int)$r['RepairID'] ?>" alt="รูปประกอบการแจ้งซ่อม" loading="lazy"></a><?php endif; ?>
                <small>แจ้งเมื่อ <?= thaiDate($r['CreatedAt']) ?> <?= date('H:i', strtotime($r['CreatedAt'])) ?> น.<?php if ($r['Status'] !== 'New'): ?> · อัปเดตล่าสุด <?= thaiDate($r['UpdatedAt']) ?> <?= date('H:i', strtotime($r['UpdatedAt'])) ?> น.<?php endif; ?></small>
            </div>
            <?php if ($actions): ?>
            <form method="POST" class="doc-actions">
                <input type="hidden" name="repair_id" value="<?= (int)$r['RepairID'] ?>">
                <?php foreach ($actions as [$next, $text, $style]): ?>
                <button type="submit" name="status" value="<?= $next ?>" class="btn-action <?= $style ?>"<?= $next === 'Cancelled' ? ' data-confirm="ยกเลิกคำร้องแจ้งซ่อมนี้ใช่ไหม?" data-ok="ยกเลิกคำร้อง"' : '' ?>><?= $text ?></button>
                <?php endforeach; ?>
            </form>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php
}

// แยกเรื่องที่ยังไม่ปิดกับประวัติ
function repairSections($repairs, $forAdmin = false) {
    $open = array_filter($repairs, fn($r) => repairIsOpen($r['Status']));
    $closed = array_filter($repairs, fn($r) => !repairIsOpen($r['Status']));
    foreach (['เรื่องที่ยังไม่เสร็จ' => $open, 'ประวัติการแจ้งซ่อม' => $closed] as $title => $rows) {
        if (!$rows) continue;
        echo "<div class=\"card\"><div class=\"section-head\"><h2>$title</h2><span>" . count($rows) . ' รายการ</span></div>';
        repairList($rows, $forAdmin);
        echo '</div>';
    }
}

// ---------- กราฟ ----------
const MONTHS_SHORT = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
const MONEY_SERIES = ['Paid' => ['paid', 'รับชำระแล้ว'], 'Pending' => ['pending', 'รอยืนยันสลิป'], 'Unpaid' => ['unpaid', 'ค้างชำระ']];

// ปัดแกนตั้งให้เป็นเลขลงตัว คืน [ค่าสูงสุดของแกน, ระยะห่างแต่ละเส้น]
function niceScale($max) {
    if ($max <= 0) return [1, 3]; // ยังไม่มีข้อมูล แสดงแค่เส้นศูนย์
    $raw = $max / 4;
    $power = 10 ** floor(log10($raw));
    foreach ([1, 2, 2.5, 5, 10] as $step) {
        if ($step * $power >= $raw) break;
    }
    $step *= $power;
    return [ceil(round($max / $step, 6)) * $step, $step];
}

function shortNumber($n) {
    return $n >= 1000000 ? rtrim(rtrim(number_format($n / 1000000, 2), '0'), '.') . ' ล้าน' : units(round($n, 2));
}

// กราฟแท่งรายเดือน ซ้อนหลายชุดได้ $url รับเดือนแล้วคืนลิงก์ หรือ null ถ้ากดไม่ได้
// $labelAll = แสดงยอดบนทุกแท่ง ไม่ใช่เฉพาะเดือนที่เลือก
function monthChart($title, $months, $series, $value, $unit, $selected, $url = null, $labelAll = false) {
    [$top, $step] = niceScale(max(array_map(fn($m) => array_sum($value($m)), $months)));
    ?>
    <div class="plot<?= $labelAll ? ' has-labels' : '' ?>" style="--cols: <?= count($months) ?>" role="group" aria-label="<?= htmlspecialchars($title) ?>">
        <?php for ($tick = 0; $tick <= $top + $step / 2; $tick += $step): ?>
        <div class="plot-line" style="bottom: <?= round($tick / $top * 100, 3) ?>%"><span><?= shortNumber($tick) ?></span></div>
        <?php endfor; ?>
        <div class="plot-cols">
            <?php foreach ($months as $m):
                $values = $value($m);
                $sum = array_sum($values);
                $link = $url ? $url($m) : null;
                $tip = ['title' => thaiMonth($m), 'rows' => []];
                foreach ($series as $key => [$class, $label]) $tip['rows'][] = [$class, $label, baht($values[$key]) . " $unit"];
                if (count($series) > 1) $tip['rows'][] = ['', 'รวม', baht($sum) . " $unit"];
                $spoken = thaiMonth($m) . ': ' . implode(', ', array_map(fn($r) => "$r[1] $r[2]", $tip['rows']));
            ?>
            <a class="plot-col<?= $m === $selected ? ' is-selected' : '' ?>" <?= $link ? 'href="' . htmlspecialchars($link) . '"' : 'role="img" tabindex="0"' ?> <?= $m === $selected ? 'aria-current="true"' : '' ?> aria-label="<?= htmlspecialchars($spoken) ?>" data-tip="<?= htmlspecialchars(json_encode($tip, JSON_UNESCAPED_UNICODE)) ?>">
                <span class="plot-stack">
                    <?php if (($labelAll || $m === $selected) && $sum > 0): ?><b class="plot-value"><?= shortNumber(round($sum)) ?></b><?php endif; ?>
                    <?php foreach (array_reverse($series, true) as $key => [$class]): if ($values[$key] <= 0) continue; ?>
                    <i class="seg seg-<?= $class ?>" style="height: <?= round($values[$key] / $top * 100, 3) ?>%"></i>
                    <?php endforeach; ?>
                </span>
                <span class="plot-month"><?= MONTHS_SHORT[(int)substr($m, 5) - 1] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

// กล่องตัวเลขเมื่อชี้ที่แท่งกราฟ วางครั้งเดียวท้ายหน้า
function chartTip() {
    ?>
    <div class="chart-tip" role="presentation" hidden></div>
    <script>
        // กล่องตัวเลขเมื่อชี้หรือโฟกัสที่แท่ง
        (() => {
            const tip = document.querySelector('.chart-tip');
            const make = (tag, text, name) => { const node = document.createElement(tag); if (text) node.textContent = text; if (name) node.className = name; return node; };
            function show(mark, x, y) {
                const { title, rows } = JSON.parse(mark.dataset.tip);
                tip.replaceChildren(make('p', title));
                for (const [color, label, value] of rows) {
                    const row = make('div');
                    row.append(make('i', '', color ? 'seg-' + color : ''), make('strong', value), make('span', label));
                    tip.append(row);
                }
                tip.hidden = false;
                const box = tip.getBoundingClientRect();
                tip.style.left = Math.max(8, Math.min(x + 14, innerWidth - box.width - 8)) + 'px';
                tip.style.top = Math.max(8, y - box.height - 14) + 'px';
            }
            const hide = () => { tip.hidden = true; };
            // ดักที่ document เพราะกราฟถูกวาดใหม่ได้เมื่อข้อมูลอัปเดต
            document.addEventListener('pointermove', e => {
                const mark = e.target.closest('[data-tip]');
                if (mark && e.pointerType === 'mouse') show(mark, e.clientX, e.clientY);
                else if (!mark) hide();
            });
            document.addEventListener('focusin', e => {
                const mark = e.target.closest('[data-tip]');
                if (!mark || !mark.matches(':focus-visible')) return;
                const box = mark.getBoundingClientRect();
                show(mark, box.left + box.width / 2, box.top + 20);
            });
            document.addEventListener('focusout', hide);
            addEventListener('scroll', hide, { passive: true });
        })();
    </script>
    <?php
}

// ---------- ประกาศ ----------
const MAX_NEWS_TITLE = 150;
const MAX_NEWS_CONTENT = 2000;

// เงื่อนไขประกาศที่ผู้เช่าคนหนึ่งเห็นได้: ของทั้งสาขาหรือส่งถึงตัวเอง และถึงเวลาประกาศแล้ว (ใช้คู่กับตาราง users u)
const NEWS_FOR_TENANT = "FROM announcements a JOIN users u ON u.UserID = ? WHERE (a.UserID = u.UserID OR (a.UserID IS NULL AND a.BranchID = u.BranchID)) AND a.PublishAt <= NOW()";
// ยังไม่ได้อ่าน: ประกาศหลังจากที่ผู้เช่าเปิดหน้าประกาศครั้งล่าสุด
const NEWS_UNREAD = "a.PublishAt > COALESCE(u.AnnouncementsSeenAt, u.CreatedAt, '2000-01-01')";

function newsTime($dateTime) {
    return thaiDate($dateTime) . ' ' . date('H:i', strtotime($dateTime)) . ' น.';
}
