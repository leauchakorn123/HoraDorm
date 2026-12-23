<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireTenant();

$contract = sentContract($pdo, $_SESSION['user_id']);

// ผู้เช่าเซ็นสัญญาของตัวเอง เซ็นได้ครั้งเดียวต่อสัญญา
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['signature'])) {
    if (!$contract) signatureReply('ยังไม่มีสัญญาเช่าให้เซ็น');
    if ((int)($_POST['document_id'] ?? 0) !== (int)$contract['DocumentID']) signatureReply('หอพักส่งสัญญาฉบับใหม่มา กรุณาโหลดหน้าใหม่และอ่านก่อนเซ็น');
    if (!isSignature($_POST['signature'])) signatureReply('ลายเซ็นไม่ถูกต้อง กรุณาเซ็นใหม่');
    $stmt = $pdo->prepare("UPDATE rental_contracts SET TenantSignature = ?, TenantSignedAt = NOW(), SignedText = ?, UpdatedAt = UpdatedAt WHERE UserID = ? AND TenantSignature IS NULL AND UpdatedAt = ?");
    $stmt->execute([$_POST['signature'], $contract['ContractText'], $_SESSION['user_id'], $contract['UpdatedAt']]);
    if (!$stmt->rowCount()) signatureReply('สัญญานี้เซ็นไปแล้ว หรือมีการแก้ไข กรุณาโหลดหน้าใหม่');
    $owner = tenantOwner($pdo, $_SESSION['user_id']);
    if ($owner) notifyOwner($pdo, $owner['AdminID'], 'ผู้เช่าเซ็นสัญญาแล้ว ห้อง ' . $owner['Username'], 'ส่งสัญญาฉบับที่มีลายเซ็นทั้งสองฝ่ายให้ผู้เช่า', "documents.php?branch_id={$owner['BranchID']}&user_id={$_SESSION['user_id']}", 'sign');
    signatureReply();
}

$stmt = $pdo->prepare("SELECT * FROM documents WHERE UserID = ? ORDER BY DocumentID DESC");
$stmt->execute([$_SESSION['user_id']]);
$documents = $stmt->fetchAll();

// เปิดหน้านี้ถือว่าอ่านแล้ว ป้ายบนแดชบอร์ดจะหายไป
if ($documents) $pdo->prepare("UPDATE users SET SeenDocumentID = ? WHERE UserID = ?")->execute([$documents[0]['DocumentID'], $_SESSION['user_id']]);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เอกสารของฉัน | HoraDorm</title>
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
            <h1>เอกสารของฉัน</h1>
            <p>ห้อง <strong><?= htmlspecialchars($_SESSION['username'] ?? '-') ?></strong></p>
        </div>

        <?php if ($contract): ?>
        <div class="card">
            <h2>ลายเซ็นในสัญญาเช่า</h2>
            <p>สัญญาวันที่ <?= thaiDate($contract['StartDate']) ?> ถึง <?= thaiDate($contract['EndDate']) ?></p>
            <?php if ($contract['TenantSignature']): ?>
            <img class="sign-img" src="<?= htmlspecialchars($contract['TenantSignature']) ?>" alt="ลายเซ็นของคุณ">
            <p class="form-note">คุณเซ็นแล้วเมื่อ <?= thaiDate($contract['TenantSignedAt']) ?> ถ้าต้องการแก้ กรุณาแจ้งเจ้าของหอพัก</p>
            <?php else: ?>
            <p class="form-note">เปิดอ่านสัญญาให้ครบก่อน แล้วค่อยเซ็นชื่อ</p>
            <div class="btn-row">
                <a href="document_file.php?id=<?= (int)$contract['DocumentID'] ?>" target="_blank" class="btn-secondary">เปิดอ่านสัญญา</a>
                <button type="button" class="btn-primary" data-sign-open>เซ็นชื่อผู้เช่า</button>
            </div>
            <?php signaturePad('ลายเซ็นผู้เช่า', 'เมื่อเซ็นแล้วถือว่าอ่านและยอมรับสัญญา และแก้เองไม่ได้', ['document_id' => $contract['DocumentID']]); ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($documents): ?>
            <div class="card"><?php documentList($documents); ?></div>
        <?php else: ?>
            <div class="empty"><strong>ยังไม่มีเอกสาร</strong>เมื่อหอพักส่งสัญญาเช่าหรือเอกสารให้ จะแสดงที่นี่</div>
        <?php endif; ?>
    </main>
</body>
</html>
