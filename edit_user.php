<?php
require 'config.php';
requireAdmin();

$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($userId <= 0) redirect('dashboard.php');

$stmt = $pdo->prepare("SELECT * FROM users WHERE UserID = ? AND AdminID = ?");
$stmt->execute([$userId, $_SESSION['admin_id']]);
$user = $stmt->fetch();

if (!$user) redirect('dashboard.php');

$error = '';
$backUrl = ($_GET['from'] ?? '') === 'room' ? "room_management.php?id={$user['BranchID']}&user_id=$userId" : 'dashboard.php'; // หน้าที่กดเข้ามา

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newUsername = trim($_POST['username']);
    $roomNumber  = trim($_POST['room_number']); // รับค่าเลขห้อง
    $firstName   = trim($_POST['first_name']);
    $lastName    = trim($_POST['last_name']);
    $phone       = trim($_POST['phone']);
    $email       = trim($_POST['email']);
    $nationalId = cleanNationalId($_POST['national_id'] ?? ''); // เลขบัตรหรือหนังสือเดินทาง
    $address    = trim((string)($_POST['address'] ?? ''));
    $newPassword = $_POST['new_password'];

    if (empty($newUsername)) {
        $error = 'กรุณากรอก Username';
    } elseif ($nationalId !== '' && $idError = nationalIdError($nationalId, true)) {
        $error = $idError;
    } elseif (mb_strlen($address, 'UTF-8') > 255) {
        $error = 'ที่อยู่ยาวเกิน 255 ตัวอักษร';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT UserID FROM users WHERE Username = ? AND UserID != ?");
            $stmt->execute([$newUsername, $userId]);
            
            if ($stmt->fetch()) {
                $error = 'Username นี้ถูกใช้งานโดยผู้ใช้อื่นแล้ว';
            } else {
                // แก้ชื่อ นามสกุล เบอร์ หรืออีเมล = รหัสผ่านกลับเป็นเบอร์โทรเหมือนตอนสร้างบัญชี และต้องตั้งรหัสใหม่เมื่อเข้าระบบ
                $changed = $firstName !== (string)$user['FirstName'] || $lastName !== (string)$user['LastName']
                    || $email !== (string)$user['Email'] || phoneDigits($phone) !== phoneDigits($user['Phone']);
                $usePhone = $newPassword === '' && $changed;
                $password = $usePhone ? phoneDigits($phone) : $newPassword;

                if ($usePhone && strlen($password) < 9) {
                    $error = 'กรุณากรอกเบอร์โทรศัพท์ให้ครบ เพื่อใช้เป็นรหัสผ่านเริ่มต้น หรือตั้งรหัสผ่านใหม่เอง';
                } elseif ($password !== '' && strlen($password) < 6) {
                    $error = 'รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร';
                } else {
                    $hash = $password === '' ? $user['PasswordHash'] : password_hash($password, PASSWORD_DEFAULT);
                    $mustChange = $password === '' ? (int)$user['MustChangePassword'] : 1;
                    $stmt = $pdo->prepare("UPDATE users SET Username=?, RoomNumber=?, FirstName=?, LastName=?, Phone=?, Email=?, NationalID=?, Address=?, PasswordHash=?, MustChangePassword=? WHERE UserID=?");
                    $stmt->execute([$newUsername, $roomNumber, $firstName, $lastName, $phone, $email, $nationalId ?: null, $address ?: null, $hash, $mustChange, $userId]);
                    $_SESSION['flash_success'] = 'อัปเดตข้อมูลสำเร็จ' . ($password === '' ? '' : ' รหัสผ่านของผู้เช่าคือ' . ($usePhone ? 'เบอร์โทรศัพท์ (เฉพาะตัวเลข)' : 'รหัสที่คุณตั้ง') . ' ผู้เช่าต้องตั้งรหัสใหม่เมื่อเข้าระบบ');
                }

                // ต้องไปหน้าใหม่ ไม่งั้นรีเฟรชแล้วรหัสผ่านที่ผู้เช่าตั้งเองจะถูกเขียนทับ
                if (empty($error)) redirect($backUrl);
            }
        } catch (Exception $e) {
            $error = errorText($e);
        }
    }

    // มีข้อผิดพลาด ให้ฟอร์มคงค่าที่เพิ่งกรอก
    $user = array_merge($user, ['Username' => $newUsername, 'RoomNumber' => $roomNumber, 'FirstName' => $firstName, 'LastName' => $lastName, 'Phone' => $phone, 'Email' => $email, 'NationalID' => $nationalId, 'Address' => $address]);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แก้ไขข้อมูลผู้ใช้ | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="<?= htmlspecialchars($backUrl) ?>">← กลับ<?= $backUrl === 'dashboard.php' ? 'แดชบอร์ด' : 'หน้าจัดการห้อง' ?></a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <div class="container narrow">
        <div class="card">
            <div class="page-header">
                <div class="page-icon">✏️</div>
                <h2>แก้ไขข้อมูลผู้เช่า</h2>
                <p>UserID: <?= $user['UserID'] ?></p>
            </div>

            <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

            <form method="POST">
                <div class="form-group">
                    <label class="form-label" for="username">Username (ใช้สำหรับล็อคอิน) <span class="req">*</span></label>
                    <input type="text" name="username" id="username" class="form-input" value="<?= htmlspecialchars($user['Username']) ?>" required>
                </div>

                <!-- เพิ่มช่องแก้ไขเลขห้อง -->
                <div class="form-group">
                    <label class="form-label" for="room_number">เลขห้องพัก</label>
                    <input type="text" name="room_number" id="room_number" class="form-input" value="<?= htmlspecialchars($user['RoomNumber'] ?? '') ?>" placeholder="เช่น A101, 204">
                </div>

                <hr>
                <p class="form-lead">ถ้าแก้ชื่อ นามสกุล เบอร์โทร หรืออีเมล รหัสผ่านจะกลับเป็นเบอร์โทรศัพท์ และผู้เช่าต้องตั้งรหัสใหม่เมื่อเข้าระบบ</p>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="first_name">ชื่อ</label>
                        <input type="text" name="first_name" id="first_name" class="form-input" value="<?= htmlspecialchars($user['FirstName'] ?? '') ?>" placeholder="ชื่อจริง">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="last_name">นามสกุล</label>
                        <input type="text" name="last_name" id="last_name" class="form-input" value="<?= htmlspecialchars($user['LastName'] ?? '') ?>" placeholder="นามสกุล">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="phone">เบอร์โทรศัพท์</label>
                    <input type="text" name="phone" id="phone" class="form-input" value="<?= htmlspecialchars($user['Phone'] ?? '') ?>" placeholder="เช่น 081-234-5678">
                </div>

                <div class="form-group">
                    <label class="form-label" for="email">อีเมล</label>
                    <input type="email" name="email" id="email" class="form-input" value="<?= htmlspecialchars($user['Email'] ?? '') ?>" placeholder="example@email.com">
                </div>

                <hr>

                <div class="form-group">
                    <label class="form-label" for="national_id">เลขบัตรประชาชน / หนังสือเดินทาง</label>
                    <input type="text" name="national_id" id="national_id" class="form-input" value="<?= htmlspecialchars(nationalIdText($user['NationalID'] ?? '')) ?>" placeholder="เช่น 1-2345-67890-12-3" maxlength="24" autocomplete="off">
                </div>

                <div class="form-group">
                    <label class="form-label" for="address">ที่อยู่ตามบัตรประชาชน</label>
                    <textarea name="address" id="address" class="form-input" rows="2" maxlength="255" placeholder="บ้านเลขที่ หมู่ ตำบล อำเภอ จังหวัด รหัสไปรษณีย์"><?= htmlspecialchars($user['Address'] ?? '') ?></textarea>
                </div>

                <hr>

                <div class="form-group">
                    <label class="form-label" for="new_password">รหัสผ่านใหม่ (เว้นว่างไว้หากไม่ต้องการเปลี่ยน)</label>
                    <input type="password" name="new_password" id="new_password" class="form-input" placeholder="อย่างน้อย 6 ตัวอักษร" minlength="6" autocomplete="new-password">
                    <p class="form-note">ถ้ากรอก จะใช้รหัสนี้แทนเบอร์โทรศัพท์</p>
                </div>

                <button type="submit" class="btn-submit">บันทึกการแก้ไข</button>
                <a href="<?= htmlspecialchars($backUrl) ?>" class="btn-cancel">ยกเลิก</a>
            </form>
        </div>
    </div>
</body>
</html>