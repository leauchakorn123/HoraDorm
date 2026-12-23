<?php
require 'config.php';
require 'ui.php';
requireAdmin();
$branchId = requireBranch($pdo)['BranchID'];

$stmt = $pdo->prepare("SELECT a.*, b.* FROM admin a JOIN branches b ON b.BranchID = ? WHERE a.AdminID = ?");
$stmt->execute([$branchId, $_SESSION['admin_id']]);
$admin = $stmt->fetch();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchName = trim($_POST['branch_name']);
    $ownerName  = trim($_POST['owner_name']);
    $address    = trim($_POST['address']);
    $phone      = trim($_POST['phone']);
    $email      = trim($_POST['email']);
    $firstName  = trim($_POST['first_name']);
    $lastName   = trim($_POST['last_name']);
    $title      = trim($_POST['title']);
    $nationalId = cleanNationalId($_POST['national_id'] ?? '');
    $bankName   = $_POST['bank_name'] ?? '';
    $bankAccountName = trim($_POST['bank_account_name'] ?? '');
    $bankAccount = preg_replace('/[\s-]/', '', $_POST['bank_account'] ?? ''); // ตัดขีดและเว้นวรรคออก

    if (empty($branchName) || empty($ownerName)) {
        $error = 'กรุณากรอกชื่อหอพักและชื่อเจ้าของให้ครบถ้วน';
    } elseif ($nationalId !== '' && $idError = nationalIdError($nationalId)) {
        $error = $idError;
    } elseif ($bankName !== '' && !in_array($bankName, BANKS, true)) {
        $error = 'กรุณาเลือกธนาคารจากรายการ';
    } elseif (count(array_filter([$bankName, $bankAccountName, $bankAccount], 'strlen')) % 3 !== 0) {
        $error = 'กรุณากรอกธนาคาร ชื่อบัญชี และเลขที่บัญชีให้ครบ หรือเว้นว่างทั้งหมด';
    } elseif (mb_strlen($bankAccountName, 'UTF-8') > 100) {
        $error = 'ชื่อบัญชียาวเกิน 100 ตัวอักษร';
    } elseif ($bankAccount !== '' && !preg_match('/^\d{10,15}$/', $bankAccount)) {
        $error = 'เลขที่บัญชีต้องเป็นตัวเลข 10 ถึง 15 หลัก';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE branches SET BranchName=?, Name=?, Address=?, Phone=?, Email=? WHERE BranchID=?");
            $stmt->execute([$branchName, $ownerName, $address, $phone, $email, $branchId]);

            $stmt = $pdo->prepare("UPDATE admin SET FirstName=?, LastName=?, Title=?, NationalID=?, BankName=?, BankAccountName=?, BankAccount=? WHERE AdminID=?");
            $stmt->execute([$firstName, $lastName, $title, $nationalId ?: null, $bankName ?: null, $bankAccountName === '' ? null : $bankAccountName, $bankAccount ?: null, $_SESSION['admin_id']]);

            $pdo->commit();
            $_SESSION['flash_success'] = 'อัปเดตข้อมูลสำเร็จ';
            redirect('dashboard.php'); // บันทึกแล้วปิดฟอร์ม
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = errorText($e);
        }
    }

    // มีข้อผิดพลาด ให้ฟอร์มคงค่าที่เพิ่งกรอก
    $admin = array_merge($admin, ['BranchName' => $branchName, 'Name' => $ownerName, 'Address' => $address, 'Phone' => $phone, 'Email' => $email, 'FirstName' => $firstName, 'LastName' => $lastName, 'Title' => $title, 'NationalID' => $nationalId, 'BankName' => $bankName, 'BankAccountName' => $bankAccountName, 'BankAccount' => $bankAccount]);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แก้ไขข้อมูล | HoraDorm</title>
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

    <div class="container narrow">
        <div class="card">
            <div class="page-header">
                <div class="page-icon">⚙️</div>
                <h2>แก้ไขข้อมูลกิจการและบัญชี</h2>
                <p>อัปเดตข้อมูลหอพักและข้อมูลส่วนตัวของคุณ</p>
            </div>

            <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

            <form method="POST">
                <div class="section-title">ข้อมูลกิจการ</div>

                <div class="form-group">
                    <label class="form-label" for="branch_name">ชื่อหอพัก <span class="req">*</span></label>
                    <input type="text" name="branch_name" id="branch_name" class="form-input" value="<?= htmlspecialchars($admin['BranchName'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="owner_name">ชื่อเจ้าของกิจการ <span class="req">*</span></label>
                    <input type="text" name="owner_name" id="owner_name" class="form-input" value="<?= htmlspecialchars($admin['Name'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="address">ที่อยู่</label>
                    <input type="text" name="address" id="address" class="form-input" value="<?= htmlspecialchars($admin['Address'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="phone">เบอร์โทรศัพท์</label>
                    <input type="text" name="phone" id="phone" class="form-input" value="<?= htmlspecialchars($admin['Phone'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="email">อีเมล</label>
                    <input type="email" name="email" id="email" class="form-input" value="<?= htmlspecialchars($admin['Email'] ?? '') ?>">
                </div>

                <div class="section-title">ข้อมูลบัญชี</div>

                <div class="form-group">
                    <label class="form-label" for="title">คำนำหน้า</label>
                    <input type="text" name="title" id="title" class="form-input" value="<?= htmlspecialchars($admin['Title'] ?? '') ?>" placeholder="เช่น นาย, นาง, นางสาว">
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="first_name">ชื่อ</label>
                        <input type="text" name="first_name" id="first_name" class="form-input" value="<?= htmlspecialchars($admin['FirstName'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="last_name">นามสกุล</label>
                        <input type="text" name="last_name" id="last_name" class="form-input" value="<?= htmlspecialchars($admin['LastName'] ?? '') ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="national_id">เลขบัตรประชาชน</label>
                    <input type="text" name="national_id" id="national_id" class="form-input" value="<?= htmlspecialchars(nationalIdText($admin['NationalID'] ?? '')) ?>" placeholder="เช่น 1-2345-67890-12-3" maxlength="20" inputmode="numeric" autocomplete="off">
                </div>

                <div class="section-title">บัญชีธนาคาร</div>

                <div class="form-group">
                    <label class="form-label" for="bank_account_name">ชื่อบัญชี</label>
                    <input type="text" name="bank_account_name" id="bank_account_name" class="form-input" maxlength="100" value="<?= htmlspecialchars($admin['BankAccountName'] ?? '') ?>" placeholder="ชื่อตามหน้าสมุดบัญชี">
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="bank_name">ธนาคาร</label>
                        <select name="bank_name" id="bank_name" class="form-input">
                            <option value="">-- เลือกธนาคาร --</option>
                            <?php foreach (BANKS as $bank): ?><option <?= ($admin['BankName'] ?? '') === $bank ? 'selected' : '' ?>><?= $bank ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="bank_account">เลขที่บัญชี</label>
                        <input type="text" name="bank_account" id="bank_account" class="form-input" inputmode="numeric" maxlength="20" value="<?= htmlspecialchars(bankAccountText($admin['BankAccount'] ?? '')) ?>" placeholder="เช่น 123-4-56789-0">
                    </div>
                </div>

                <button type="submit" class="btn-submit">บันทึกการแก้ไข</button>
            </form>
        </div>
    </div>
</body>
</html>