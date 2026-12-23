<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
requireBranch($pdo, $branchId);

$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
$datesConfirmed = isset($_SESSION['flash_dates']); // เพิ่งยืนยันวันที่ เปิดฟอร์มไว้ให้แนบไฟล์ต่อ
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_dates']);

// ผู้เช่าที่เลือก (ต้องอยู่ในสาขานี้และเป็นของ Admin คนนี้เท่านั้น)
$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$tenant = null;
if ($userId > 0) {
    $stmt = $pdo->prepare("SELECT u.UserID, u.Username, u.RoomNumber, c.StartDate, c.EndDate, c.UpdatedAt AS ContractUpdated, c.TenantSignature, c.TenantSignedAt, c.SignedText, c.DraftText, c.DraftHash FROM users u LEFT JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.UserID = ? AND u.AdminID = ? AND u.BranchID = ?");
    $stmt->execute([$userId, $_SESSION['admin_id'], $branchId]);
    $tenant = $stmt->fetch() ?: null;
    if (!$tenant) $error = 'ไม่พบผู้เช่าที่เลือก กรุณาเลือกใหม่';
}
$contractStart = $tenant['StartDate'] ?? '';
$contractEnd = $tenant['EndDate'] ?? '';

$pageUrl = "documents.php?branch_id=$branchId" . ($tenant ? '&user_id=' . $tenant['UserID'] : '');

// ลายเซ็นผู้ให้เช่า เซ็นครั้งเดียวใช้กับทุกห้อง
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['signature'])) {
    if (!isSignature($_POST['signature'])) signatureReply('ลายเซ็นไม่ถูกต้อง กรุณาเซ็นใหม่');
    $pdo->prepare("UPDATE admin SET Signature = ? WHERE AdminID = ?")->execute([$_POST['signature'], $_SESSION['admin_id']]);
    signatureReply();
}
$stmt = $pdo->prepare("SELECT Signature FROM admin WHERE AdminID = ?");
$stmt->execute([$_SESSION['admin_id']]);
$ownerSignature = (string)$stmt->fetchColumn();

// ให้ผู้เช่าเซ็นใหม่
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && isset($_POST['reset_sign'])) {
    $pdo->prepare("UPDATE rental_contracts SET TenantSignature = NULL, TenantSignedAt = NULL, SignedText = NULL, UpdatedAt = UpdatedAt WHERE UserID = ?")->execute([$tenant['UserID']]);
    // ให้ป้ายรอเซ็นสัญญาขึ้นที่ผู้เช่าอีกครั้ง
    $pdo->prepare("UPDATE users SET SeenDocumentID = LEAST(SeenDocumentID, (SELECT COALESCE(MAX(DocumentID), 1) - 1 FROM documents WHERE UserID = ? AND DocType = ?)) WHERE UserID = ?")->execute([$tenant['UserID'], DOC_TYPES[0], $tenant['UserID']]);
    $_SESSION['flash_success'] = 'ล้างลายเซ็นแล้ว ผู้เช่าเซ็นใหม่ได้ในหน้าเอกสารของฉัน';
    redirect($pageUrl);
}

// ลบเอกสาร
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_doc'])) {
    $stmt = $pdo->prepare("SELECT d.DocumentID, d.FileName FROM documents d JOIN users u ON u.UserID = d.UserID WHERE d.DocumentID = ? AND u.AdminID = ? AND u.BranchID = ?");
    $stmt->execute([(int)$_POST['delete_doc'], $_SESSION['admin_id'], $branchId]);
    if ($doc = $stmt->fetch()) {
        $pdo->prepare("DELETE FROM documents WHERE DocumentID = ?")->execute([$doc['DocumentID']]);
        deleteDocumentFiles([$doc['FileName']]);
        $_SESSION['flash_success'] = 'ลบเอกสารแล้ว';
    } else {
        $_SESSION['flash_error'] = 'ไม่พบเอกสารที่ต้องการลบ';
    }
    redirect($pageUrl);
}

// ปุ่มยืนยันวันที่: บันทึกแค่วันสัญญาไว้ใช้ในร่างสัญญา ผู้เช่ายังไม่เห็น
// ปุ่มส่งให้ผู้เช่า: บันทึกวันสัญญาพร้อมส่งไฟล์
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant) {
    $file = $_FILES['doc_file'] ?? null;
    $datesOnly = isset($_POST['confirm_dates']);
    $hasFile = !$datesOnly && $file && $file['error'] !== UPLOAD_ERR_NO_FILE;

    if (!isset($_POST['contract_start'], $_POST['contract_end'])) {
        $error = 'ไฟล์มีขนาดใหญ่เกินไป ข้อมูลยังไม่ถูกบันทึก'; // PHP ทิ้งข้อมูลฟอร์มเมื่อไฟล์ใหญ่เกินกำหนด
    } else {
        $contractStart = trim($_POST['contract_start']);
        $contractEnd = trim($_POST['contract_end']);
        $error = contractError($contractStart, $contractEnd);
        if (!$error && $hasFile) $error = documentError($file, $_POST['doc_type'] ?? '');
        if (!$error && $datesOnly && $contractStart === '' && empty($tenant['StartDate'])) $error = 'กรุณาเลือกวันเริ่มและวันสิ้นสุดสัญญา';
        if (!$error && !$datesOnly && $ownerSignature === '') $error = 'กรุณาเซ็นชื่อผู้ให้เช่าก่อน จึงจะส่งเอกสารให้ผู้เช่าได้';
        if (!$error && !$datesOnly && !$hasFile) $error = 'กรุณาเลือกไฟล์ PDF ที่จะส่งให้ผู้เช่า';

        // เป็นไฟล์จากร่างที่ยืนยันไว้หรือไม่ ถ้าเลือกไฟล์เองระบบไม่รู้เนื้อหา
        $isContract = !$error && $hasFile && $_POST['doc_type'] === DOC_TYPES[0];
        $isDraft = $isContract && $tenant['DraftHash'] && hash_file('sha256', $file['tmp_name']) === $tenant['DraftHash'];
        if ($isDraft && [$contractStart, $contractEnd] !== [$tenant['StartDate'], $tenant['EndDate']]) $error = 'วันที่ไม่ตรงกับร่างที่ยืนยันไว้ กรุณากดยืนยันวันที่ แล้วยืนยันร่างสัญญาใหม่';
    }

    if (!$error) {
        $savedPath = '';
        try {
            $messages = [];
            $pdo->beginTransaction();
            if ($contractStart !== '' || !empty($tenant['StartDate'])) {
                saveContract($pdo, $tenant['UserID'], $contractStart, $contractEnd);
                $messages[] = $contractStart === '' ? 'ล้างวันสัญญาเช่าแล้ว' : ($datesOnly ? 'ยืนยันวันที่แล้ว กดร่างสัญญาเช่า ตรวจให้ครบ แล้วกดยืนยันร่างสัญญา' : 'บันทึกสัญญาเช่าแล้ว สิ้นสุดวันที่ ' . thaiDate($contractEnd));
            }
            if ($hasFile) {
                $savedPath = saveDocument($pdo, $tenant['UserID'], $_POST['doc_type'], $file, $isDraft ? $tenant['DraftText'] : null);
                $messages[] = 'ส่งเอกสาร ' . $file['name'] . ' ให้ผู้เช่าแล้ว';
                // ลายเซ็นผู้เช่าใช้ได้เฉพาะเนื้อหาที่เซ็นไว้ ถ้าต่างไปต้องเซ็นใหม่
                if ($isContract && $tenant['TenantSignature'] && !($isDraft && $tenant['DraftText'] === $tenant['SignedText'])) {
                    $pdo->prepare("UPDATE rental_contracts SET TenantSignature = NULL, TenantSignedAt = NULL, SignedText = NULL, UpdatedAt = UpdatedAt WHERE UserID = ?")->execute([$tenant['UserID']]);
                    $messages[] = 'ผู้เช่าต้องเซ็นใหม่ เพราะไม่ใช่ฉบับเดิมที่เซ็นไว้';
                }
                if ($isDraft) $pdo->prepare("UPDATE rental_contracts SET DraftText = NULL, DraftHash = NULL, UpdatedAt = UpdatedAt WHERE UserID = ?")->execute([$tenant['UserID']]);
            }
            $pdo->commit();
            if ($isDraft) deleteDocumentFiles([draftFile($tenant['UserID'])]);
            $_SESSION['flash_success'] = implode(' และ', $messages);
            if ($datesOnly) $_SESSION['flash_dates'] = true;
            if ($hasFile) notifyTenants($pdo, $tenant['UserID'], $isContract ? 'สัญญาเช่ามาแล้ว' : 'เอกสารใหม่จากหอพัก', $isContract ? 'อ่านสัญญาและเซ็นชื่อได้ในหน้าเอกสารของฉัน' : $_POST['doc_type'] . ': ' . $file['name'], 'tenant_documents.php', 'doc');
            redirect($pageUrl); // กันส่งไฟล์ซ้ำเมื่อกดรีเฟรช
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($savedPath) unlink($savedPath);
            error_log('Document upload: ' . $e->getMessage());
            $error = 'บันทึกไม่สำเร็จ กรุณาลองใหม่';
        }
    }
}

// เอกสารของผู้เช่าที่เลือก หรือทั้งสาขาถ้ายังไม่ได้เลือก
$stmt = $pdo->prepare("SELECT d.*, c.EndDate" . ($tenant ? '' : ', u.Username') . " FROM documents d JOIN users u ON u.UserID = d.UserID LEFT JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.AdminID = ? AND u.BranchID = ?" . ($tenant ? ' AND u.UserID = ?' : '') . " ORDER BY d.DocumentID DESC");
$stmt->execute($tenant ? [$_SESSION['admin_id'], $branchId, $tenant['UserID']] : [$_SESSION['admin_id'], $branchId]);
$documents = $stmt->fetchAll();

// ยืนยันวันที่แล้ว แต่ยังไม่ได้ส่งไฟล์สัญญาเช่าฉบับของวันที่นี้
$contractPending = $tenant && $tenant['StartDate'] && !array_filter($documents, fn($d) => $d['DocType'] === DOC_TYPES[0] && $d['UploadedAt'] >= $tenant['ContractUpdated']);

// ร่างที่ยืนยันแล้ว รอส่ง ให้ช่องเลือกไฟล์เลือกไว้เลย
$draftReady = $tenant && $tenant['DraftHash'] && is_file(DOC_DIR . draftFile($tenant['UserID']));

// รายชื่อให้เลือก ถ้ายังไม่ได้เลือกผู้เช่า
$tenants = [];
if (!$tenant) {
    $stmt = $pdo->prepare("SELECT UserID, Username, FirstName, LastName FROM users WHERE AdminID = ? AND BranchID = ? ORDER BY Username");
    $stmt->execute([$_SESSION['admin_id'], $branchId]);
    $tenants = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการเอกสาร | HoraDorm</title>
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

        <div class="card">
            <?php if ($tenant): ?>
            <div class="header-section">
                <h2>สัญญาเช่าและเอกสาร (ห้อง <?= htmlspecialchars($tenant['Username']) ?>)</h2>
                <div class="btn-row"><?= contractBadge($tenant['EndDate']) ?><a href="contract_form.php?branch_id=<?= $branchId ?>&user_id=<?= (int)$tenant['UserID'] ?>" class="btn-secondary" id="draft_link">ร่างสัญญาเช่า</a></div>
            </div>
            <?php if ($tenant['TenantSignature']): ?>
            <div class="sign-state">
                <strong>ผู้เช่าเซ็นแล้วเมื่อ <?= thaiDate($tenant['TenantSignedAt']) ?></strong>
                <p><?= $tenant['SignedText'] ? 'เปิดร่างสัญญาเช่าแล้วกดยืนยันร่างสัญญา เพื่อส่งฉบับที่มีลายเซ็นครบให้ผู้เช่า' : 'ฉบับนี้แนบไฟล์เอง ระบบไม่รู้เนื้อหา ถ้าส่งสัญญาใหม่ผู้เช่าต้องเซ็นอีกครั้ง' ?></p>
                <img class="sign-img" src="<?= htmlspecialchars($tenant['TenantSignature']) ?>" alt="ลายเซ็นผู้เช่า">
                <form method="POST" class="btn-row" data-confirm="ให้ผู้เช่าเซ็นใหม่ใช่ไหม?&#10;ลายเซ็นเดิมของผู้เช่าจะถูกลบ">
                    <button type="submit" name="reset_sign" value="1" class="btn-action btn-delete">ให้ผู้เช่าเซ็นใหม่</button>
                </form>
            </div>
            <?php elseif ($tenant['StartDate'] && !$contractPending): ?>
            <div class="sign-state"><strong>รอผู้เช่าเซ็นชื่อ</strong><p>ผู้เช่าเซ็นได้ในหน้าเอกสารของฉัน จากบัญชีของตัวเอง</p></div>
            <?php endif; ?>
            <?php formFold($success && !$error && !$datesConfirmed, 'แก้ไขสัญญาหรือส่งเอกสารเพิ่ม'); ?>
            <form method="POST" enctype="multipart/form-data">
                <div class="section-title">1. กำหนดวันสัญญาและเซ็นชื่อ</div>
                <?php contractFields($contractStart, $contractEnd); ?>
                <div class="btn-row">
                    <button type="submit" name="confirm_dates" value="1" class="btn-primary">ยืนยันวันที่</button>
                    <button type="button" class="btn-secondary" data-sign-open><?= $ownerSignature ? 'เปลี่ยนลายเซ็น' : 'เซ็นชื่อผู้ให้เช่า' ?></button>
                </div>
                <img class="sign-img" data-sign-img alt="ลายเซ็นผู้ให้เช่า"<?= $ownerSignature ? ' src="' . htmlspecialchars($ownerSignature) . '"' : ' hidden' ?>>
                <p class="form-note"><?= $contractPending ? 'ยืนยันวันที่แล้ว ผู้เช่าจะเห็นวันสัญญาเมื่อคุณส่งไฟล์สัญญาเช่า' : 'วันที่และลายเซ็นจะไปอยู่ในร่างสัญญาให้ โดยยังไม่ส่งให้ผู้เช่า' ?><?= $tenant['TenantSignature'] ? ' · ถ้าเปลี่ยนวันที่ ผู้เช่าต้องเซ็นใหม่' : '' ?></p>

                <div class="section-title">2. แนบไฟล์ส่งให้ผู้เช่า</div>
                <div class="form-group">
                    <label class="form-label" for="doc_type">ประเภทเอกสาร</label>
                    <select name="doc_type" id="doc_type" class="form-input">
                        <?php foreach (DOC_TYPES as $type): ?>
                        <option <?= ($_POST['doc_type'] ?? '') === $type ? 'selected' : '' ?>><?= $type ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="doc_file">เลือกไฟล์ (PDF ไม่เกิน 10 MB) ผู้เช่าจะเปิดดูและดาวน์โหลดได้</label>
                    <input type="file" name="doc_file" id="doc_file" class="form-input" accept=".pdf,application/pdf">
                    <p class="form-note" id="draft_note"<?= $draftReady ? '' : ' hidden' ?>>เลือกไฟล์จากร่างที่ยืนยันแล้วให้แล้ว <a href="document_file.php?draft=<?= (int)$tenant['UserID'] ?>" target="_blank">เปิดดูก่อนส่ง</a></p>
                    <?php if ($tenant['SignedText']): ?><p class="form-note">ผู้เช่าเซ็นแล้ว ถ้าส่งสัญญาที่เนื้อหาต่างจากเดิม หรือเลือกไฟล์สัญญาเอง ผู้เช่าต้องเซ็นใหม่</p><?php endif; ?>
                </div>

                <button type="submit" class="btn-submit" id="send_doc">บันทึกและส่งให้ผู้เช่า</button>
            </form>
            </details>
            <?php else: ?>
            <div class="page-header"><h2>เลือกห้องที่ต้องการจัดการสัญญาและเอกสาร</h2></div>
            <?php if (empty($tenants)): ?>
                <div class="empty">ยังไม่มีผู้เช่าในสาขานี้</div>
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
            <?php endif; ?>
        </div>

        <?php if ($tenant) signaturePad('ลายเซ็นผู้ให้เช่า', 'เซ็นครั้งเดียว ใช้กับสัญญาของทุกห้อง'); ?>

        <?php if ($documents): ?>
        <div class="card">
            <div class="page-header"><h2>เอกสารที่ส่งแล้ว<?= $tenant ? '' : 'ทั้งสาขา' ?></h2></div>
            <?php documentList($documents, true); ?>
        </div>
        <?php endif; ?>
    </div>
    <script>
        document.getElementById('doc_file')?.addEventListener('change', event => {
            const file = event.target.files[0];
            event.target.setCustomValidity(file && file.size > <?= MAX_DOC_BYTES ?> ? 'ไฟล์มีขนาดใหญ่เกิน 10 MB' : '');
            event.target.reportValidity();
        });
        <?php if ($draftReady): ?>
        // ใส่ไฟล์ร่างที่ยืนยันแล้วลงในช่องเลือกไฟล์
        (async () => {
            const input = document.getElementById('doc_file'), note = document.getElementById('draft_note');
            try {
                const response = await fetch('document_file.php?draft=<?= (int)$tenant['UserID'] ?>', { cache: 'no-store' });
                if (!response.ok) throw new Error();
                const list = new DataTransfer();
                list.items.add(new File([await response.blob()], <?= json_encode('สัญญาเช่า-' . $tenant['Username'] . '.pdf', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, { type: 'application/pdf' }));
                if (!input.files.length) input.files = list.files;
            } catch { note.textContent = 'เลือกไฟล์ร่างให้ไม่สำเร็จ กรุณาโหลดหน้าใหม่'; }
            input.addEventListener('change', () => { note.hidden = true; });
        })();
        <?php endif; ?>
        // ต้องมีไฟล์เฉพาะตอนกดส่ง ไม่ใช่ตอนยืนยันวันที่
        const signed = () => !document.querySelector('[data-sign-img]').hidden;
        document.getElementById('send_doc')?.addEventListener('click', event => {
            document.getElementById('doc_file').required = true;
            if (signed()) return;
            event.preventDefault();
            tell('ยังส่งให้ผู้เช่าไม่ได้\nกดปุ่มเซ็นชื่อผู้ให้เช่าก่อน แล้วเปิดร่างสัญญาเช่าเพื่อยืนยัน');
        });
        document.querySelector('[name="confirm_dates"]')?.addEventListener('click', () => { document.getElementById('doc_file').required = false; });
        // เปลี่ยนวันที่แล้วยังไม่ยืนยัน ร่างสัญญาจะยังเป็นวันเดิม
        document.getElementById('draft_link')?.addEventListener('click', event => {
            const saved = <?= json_encode([$tenant['StartDate'] ?? '', $tenant['EndDate'] ?? '']) ?>;
            const confirmed = ['contract_start', 'contract_end'].every((id, i) => document.getElementById(id).value === saved[i]);
            if (confirmed && signed()) return;
            event.preventDefault();
            tell(confirmed ? 'ยังไม่ได้เซ็นชื่อผู้ให้เช่า\nเซ็นก่อน ลายเซ็นจะได้ไปอยู่ในร่างสัญญา' : 'ยังไม่ได้ยืนยันวันที่\nกดปุ่มยืนยันวันที่ก่อน แล้วค่อยเปิดร่างสัญญาเช่า');
        });
    </script>
</body>
</html>