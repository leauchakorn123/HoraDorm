<?php
require 'config.php';
requireAdmin();

$error = '';
$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$branch = requireBranch($pdo, $branchId ?: null); // ผู้เช่าใหม่จะอยู่ในสาขานี้
$usernamePrefix = mb_substr(preg_replace('/\s+/u', '', $branch['BranchName']), 0, 29) . '-'; // เช่น TJ1-

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username  = trim($_POST['username']);
    $password  = $_POST['password'];
    $roomNumber= trim($_POST['room_number']); // รับค่าเลขห้อง
    $firstName = trim($_POST['first_name']);
    $lastName  = trim($_POST['last_name']);
    $phone     = trim($_POST['phone']);
    $email     = trim($_POST['email']);
    $nationalId = cleanNationalId($_POST['national_id'] ?? ''); // เลขบัตรหรือหนังสือเดินทาง
    $address    = trim((string)($_POST['address'] ?? ''));
    $role      = 'Tenant';
    if ($password === '') $password = phoneDigits($phone); // รหัสเริ่มต้น ผู้เช่าต้องเปลี่ยนเมื่อเข้าครั้งแรก

    if (empty($username)) {
        $error = 'กรุณากรอกชื่อผู้ใช้';
    } elseif ($nationalId !== '' && $idError = nationalIdError($nationalId, true)) {
        $error = $idError;
    } elseif (mb_strlen($address, 'UTF-8') > 255) {
        $error = 'ที่อยู่ยาวเกิน 255 ตัวอักษร';
    } elseif ($password === '') {
        $error = 'กรุณากรอกเบอร์โทรศัพท์ เพื่อใช้เป็นรหัสผ่านเริ่มต้น หรือตั้งรหัสผ่านเอง';
    } elseif ($_POST['password'] === '' && strlen($password) < 9) {
        $error = 'เบอร์โทรศัพท์ไม่ครบ ใช้เป็นรหัสผ่านเริ่มต้นไม่ได้';
    } elseif (strlen($password) < 6) {
        $error = 'รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT UserID FROM users WHERE Username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $error = 'ชื่อผู้ใช้นี้มีอยู่แล้ว';
            } else {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (Username, PasswordHash, Role, RoomNumber, FirstName, LastName, Phone, Email, NationalID, Address, AdminID, BranchID, MustChangePassword) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
                $stmt->execute([$username, $hashedPassword, $role, $roomNumber, $firstName, $lastName, $phone, $email, $nationalId ?: null, $address ?: null, $_SESSION['admin_id'], $branch['BranchID']]);
                $_SESSION['flash_success'] = "สร้างบัญชี $username แล้ว รหัสผ่านเริ่มต้นคือ" . ($_POST['password'] === '' ? 'เบอร์โทรศัพท์ (เฉพาะตัวเลข)' : 'รหัสที่คุณตั้ง') . ' ผู้เช่าต้องตั้งรหัสใหม่เมื่อเข้าครั้งแรก';
                redirect('dashboard.php'); // บันทึกแล้วปิดฟอร์ม
            }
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
    <title>สร้างบัญชีผู้เช่า | HoraDorm</title>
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
                <div class="page-icon">🏠</div>
                <h2>สร้างบัญชีผู้เช่าใหม่</h2>
                <p>สาขา <?= htmlspecialchars($branch['BranchName']) ?></p>
            </div>

            <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

            <form method="POST">
                
                <div class="form-group">
                    <label class="form-label" for="room_number">เลขห้องพัก</label>
                    <input type="text" name="room_number" id="room_number" class="form-input" value="<?= htmlspecialchars($_POST['room_number'] ?? '') ?>" placeholder="เช่น 1001" maxlength="20" autofocus>
                </div>

                <div class="form-group">
                    <label class="form-label" for="username">ชื่อผู้ใช้ (Username) <span class="req">*</span></label>
                    <input type="text" name="username" id="username" class="form-input" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" data-prefix="<?= htmlspecialchars($usernamePrefix) ?>" placeholder="เช่น <?= htmlspecialchars($usernamePrefix) ?>1001" maxlength="50" required>
                    <p class="form-note">ตั้งให้อัตโนมัติจากชื่อสาขาและเลขห้อง แก้ไขเองได้ ผู้เช่าใช้ชื่อนี้เข้าสู่ระบบ</p>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">รหัสผ่านเริ่มต้น</label>
                    <input type="password" name="password" id="password" class="form-input" placeholder="เว้นว่าง = ใช้เบอร์โทรศัพท์" minlength="6" autocomplete="new-password">
                    <p class="form-note">เป็นรหัสชั่วคราว ผู้เช่าต้องตั้งรหัสใหม่เมื่อเข้าสู่ระบบครั้งแรก</p>
                </div>

                <hr>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="first_name">ชื่อ</label>
                        <input type="text" name="first_name" id="first_name" class="form-input" value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>" placeholder="ชื่อจริง">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="last_name">นามสกุล</label>
                        <input type="text" name="last_name" id="last_name" class="form-input" value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" placeholder="นามสกุล">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="national_id">เลขบัตรประชาชน / หนังสือเดินทาง</label>
                    <input type="text" name="national_id" id="national_id" class="form-input" value="<?= htmlspecialchars($_POST['national_id'] ?? '') ?>" placeholder="เช่น 1-2345-67890-12-3" maxlength="24" autocomplete="off">
                </div>

                <div class="form-group">
                    <label class="form-label" for="address">ที่อยู่ตามบัตรประชาชน</label>
                    <textarea name="address" id="address" class="form-input" rows="2" maxlength="255" placeholder="บ้านเลขที่ หมู่ ตำบล อำเภอ จังหวัด รหัสไปรษณีย์"><?= htmlspecialchars($_POST['address'] ?? '') ?></textarea>
                </div>

                <div class="form-group">
                    <label class="form-label" for="phone">เบอร์โทรศัพท์</label>
                    <input type="text" name="phone" id="phone" class="form-input" value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>" placeholder="เช่น 081-234-5678" inputmode="tel">
                </div>

                <div class="form-group">
                    <label class="form-label" for="email">อีเมล</label>
                    <input type="email" name="email" id="email" class="form-input" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" placeholder="example@email.com">
                </div>

                <button type="submit" class="btn-submit">สร้างบัญชีผู้เช่า</button>
            </form>
        </div>
    </div>
    <script>
        // เติม Username เป็น สาขา-เลขห้อง จนกว่าผู้ใช้จะแก้เอง
        const room = document.getElementById('room_number');
        const username = document.getElementById('username');
        let edited = username.value !== '';
        username.addEventListener('input', () => { edited = username.value !== ''; });
        room.addEventListener('input', () => {
            if (edited) return;
            const number = room.value.replace(/\s+/g, '');
            username.value = number ? username.dataset.prefix + number : '';
        });
    </script>
</body>
</html>