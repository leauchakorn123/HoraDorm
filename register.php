<?php
require 'config.php';

if (isLoggedIn()) redirect('dashboard.php');

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email      = trim($_POST['email']);
    $userId     = trim($_POST['user_id']);
    $password   = $_POST['password'];
    $firstName  = trim($_POST['first_name']);
    $lastName   = trim($_POST['last_name']);
    $title      = trim($_POST['title']);
    $nationalId = cleanNationalId($_POST['national_id'] ?? '');

    if (empty($userId) || empty($password)) {
        $error = 'กรุณากรอกข้อมูลให้ครบถ้วน';
    } elseif (strlen($password) < 6) {
        $error = 'รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร';
    } elseif ($idError = nationalIdError($nationalId)) {
        $error = $idError;
    } else {
        try {
            $stmt = $pdo->prepare("SELECT AdminID FROM admin WHERE UserID = ?");
            $stmt->execute([$userId]);
            if ($stmt->fetch()) {
                $error = 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว';
            } else {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO admin (UserID, PasswordHash, FirstName, LastName, Title, Email, NationalID) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$userId, $hashedPassword, $firstName, $lastName, $title, $email, $nationalId]);
                $_SESSION['flash_success'] = 'สมัครสมาชิกสำเร็จ! เข้าสู่ระบบเพื่อสร้างสาขาแรก';
                redirect('login.php'); // บันทึกแล้วปิดฟอร์ม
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
    <title>สมัครสมาชิก | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body class="auth">
    <aside class="auth-art">
        <strong>HoraDorm</strong>
        <p>ดูแลทุกห้อง ทุกบิล ทุกสาขา ในที่เดียว</p>
    </aside>
    <script src="assets/scene.js?v=<?= filemtime('assets/scene.js') ?>" data-city="<?= filemtime('assets/scene3d.js') ?>" data-skip="<?= empty($error) ? '' : '1' ?>"></script>
    <main class="auth-form">
        <div class="register-card">
            <!-- โลโก้ -->
            <div class="logo-wrap">
                <h1 class="logo-title">สมัครสมาชิกเจ้าของหอพัก</h1>
                <div class="logo-subtitle">สมัครเสร็จแล้วเข้าสู่ระบบเพื่อสร้างสาขาของคุณ</div>
            </div>

            <!-- แจ้งเตือน -->
            <?php if ($error): ?>
                <div class="alert alert-error">
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST">

                <!-- ข้อมูลบัญชี -->
                <div class="section-title">ข้อมูลบัญชีผู้ดูแล</div>

                <div class="form-group">
                    <label class="form-label" for="user_id">ชื่อผู้ใช้ <span class="req">*</span></label>
                    <input type="text" name="user_id" id="user_id" class="form-input" value="<?= htmlspecialchars($_POST['user_id'] ?? '') ?>" placeholder="ใช้สำหรับเข้าสู่ระบบ" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">รหัสผ่าน <span class="req">*</span></label>
                    <div class="input-wrap">
                        <input type="password" name="password" id="password" class="form-input"
                               placeholder="อย่างน้อย 6 ตัวอักษร" required minlength="6">
                        <button type="button" class="toggle-pwd" onclick="togglePassword(this)">แสดง</button>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="title">คำนำหน้า</label>
                        <input type="text" name="title" id="title" class="form-input" value="<?= htmlspecialchars($_POST['title'] ?? '') ?>" placeholder="เช่น นาย, นาง, นางสาว">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="first_name">ชื่อ</label>
                        <input type="text" name="first_name" id="first_name" class="form-input" value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>" placeholder="ชื่อจริง">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="last_name">นามสกุล</label>
                    <input type="text" name="last_name" id="last_name" class="form-input" value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" placeholder="นามสกุล">
                </div>

                <div class="form-group">
                    <label class="form-label" for="national_id">เลขบัตรประชาชน <span class="req">*</span></label>
                    <input type="text" name="national_id" id="national_id" class="form-input" value="<?= htmlspecialchars($_POST['national_id'] ?? '') ?>" placeholder="เช่น 1-2345-67890-12-3" maxlength="20" inputmode="numeric" autocomplete="off" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="email">อีเมล</label>
                    <input type="email" name="email" id="email" class="form-input" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" placeholder="example@email.com">
                </div>

                <button type="submit" class="btn-submit">สมัครสมาชิก</button>
            </form>

            <div class="footer-text">
                มีบัญชีแล้ว? <a href="login.php">เข้าสู่ระบบ</a>
            </div>
        </div>

        <p class="copyright">© <?= date('Y') ?> HoraDorm. All rights reserved.</p>
    </main>

    <script>
        function togglePassword(button) {
            const pwd = document.getElementById('password');
            pwd.type = pwd.type === 'password' ? 'text' : 'password';
            button.textContent = pwd.type === 'password' ? 'แสดง' : 'ซ่อน';
        }
    </script>
</body>
</html>