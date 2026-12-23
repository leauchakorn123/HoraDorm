<?php
require 'config.php';
requireAdmin();

$error = '';
$success = '';

// ยังไม่มีสาขา = เพิ่งเข้าระบบครั้งแรก
$stmt = $pdo->prepare("SELECT COUNT(*) FROM branches WHERE AdminID = ?");
$stmt->execute([$_SESSION['admin_id']]);
$isFirst = $stmt->fetchColumn() == 0;

// เติมข้อมูลเจ้าของให้เป็นค่าเริ่มต้น
$stmt = $pdo->prepare("SELECT FirstName, LastName, Email FROM admin WHERE AdminID = ?");
$stmt->execute([$_SESSION['admin_id']]);
$owner = $stmt->fetch();
$form = $_POST + ['branch_name' => '', 'owner_name' => trim($owner['FirstName'] . ' ' . $owner['LastName']), 'address' => '', 'phone' => '', 'email' => $owner['Email'] ?? ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchName = trim($_POST['branch_name']);
    $ownerName  = trim($_POST['owner_name']); // ชื่อผู้จัดการสาขา
    $address    = trim($_POST['address']);
    $phone      = trim($_POST['phone']);
    $email      = trim($_POST['email']);

    if (empty($branchName) || empty($ownerName)) {
        $error = 'กรุณากรอกชื่อสาขาและชื่อผู้จัดการ';
    } else {
        try {
            $stmt = $pdo->prepare("INSERT INTO branches (AdminID, BranchName, Name, Address, Phone, Email) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$_SESSION['admin_id'], $branchName, $ownerName, $address, $phone, $email]);
            
            $_SESSION['branch_id'] = $pdo->lastInsertId();
            $_SESSION['flash_success'] = "สร้างสาขา $branchName สำเร็จ";
            redirect('dashboard.php');
        } catch (Exception $e) {
            $error = errorText($e);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สร้างสาขาใหม่ | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <?php if (!$isFirst): ?><a href="branches.php">← สาขาทั้งหมด</a><?php endif; ?>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>
    <div class="container narrow">
        <div class="card">
            <div class="page-header">
                <div class="page-icon">🏢</div>
                <h2><?= $isFirst ? 'สร้างสาขาแรกของคุณ' : 'สร้างสาขาใหม่' ?></h2>
                <p><?= $isFirst ? 'สร้างสาขาก่อนเริ่มใช้งาน เพิ่มสาขาอื่นภายหลังได้ไม่จำกัด' : 'สร้างเสร็จแล้วจะเข้าแดชบอร์ดของสาขานี้ทันที' ?></p>
            </div>
            <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <form method="POST">
                <div class="form-group">
                    <label class="form-label" for="branch_name">ชื่อสาขา / ชื่อหอพัก <span class="req">*</span></label>
                    <input type="text" name="branch_name" id="branch_name" value="<?= htmlspecialchars($form['branch_name']) ?>" class="form-input" required placeholder="เช่น TJ2">
                </div>
                <div class="form-group">
                    <label class="form-label" for="owner_name">ชื่อผู้จัดการสาขา <span class="req">*</span></label>
                    <input type="text" name="owner_name" id="owner_name" value="<?= htmlspecialchars($form['owner_name']) ?>" class="form-input" required placeholder="เช่น สมชาย ใจดี">
                </div>
                <div class="form-group">
                    <label class="form-label" for="address">ที่อยู่</label>
                    <input type="text" name="address" id="address" value="<?= htmlspecialchars($form['address']) ?>" class="form-input" placeholder="ที่ตั้งสาขา">
                </div>
                <div class="form-group">
                    <label class="form-label" for="phone">เบอร์โทรศัพท์</label>
                    <input type="text" name="phone" id="phone" value="<?= htmlspecialchars($form['phone']) ?>" class="form-input" placeholder="08X-XXX-XXXX">
                </div>
                <div class="form-group">
                    <label class="form-label" for="email">อีเมล</label>
                    <input type="email" name="email" id="email" value="<?= htmlspecialchars($form['email']) ?>" class="form-input" placeholder="email@example.com">
                </div>
                <button type="submit" class="btn-submit">สร้างสาขา</button>
                <?php if (!$isFirst): ?><a href="branches.php" class="btn-cancel">ยกเลิก</a><?php endif; ?>
            </form>
        </div>
    </div>
</body>
</html>