<?php
require 'config.php';

if (isLoggedIn()) {
    if (isAdmin()) redirect('branches.php');
    if (isTenant()) redirect('tenant_dashboard.php');
    redirect('login.php');
}

$error = $_SESSION['flash_error'] ?? ''; // เช่น ถูกปิดบัญชีระหว่างใช้งาน
$success = $_SESSION['flash_success'] ?? ''; // เช่น เพิ่งสมัครสมาชิก
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId   = trim($_POST['user_id']);
    $password = $_POST['password'];

    // 1) ค้นหาใน admin
    $stmt = $pdo->prepare("SELECT * FROM admin WHERE UserID = ?");
    $stmt->execute([$userId]);
    $admin = $stmt->fetch();

    if ($admin && password_verify($password, $admin['PasswordHash'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id']     = $admin['AdminID'];
        $_SESSION['admin_name']   = trim(($admin['Title'] ?? '') . ' ' . $admin['FirstName'] . ' ' . $admin['LastName']);
        $_SESSION['admin_userid'] = $admin['UserID'];
        $_SESSION['role']         = 'Admin';
        unset($_SESSION['branch_id']);
        redirect('branches.php'); // เลือกหรือสร้างสาขาก่อนเข้าแดชบอร์ด
    }

    // 2) ค้นหาใน users (Tenant)
    $stmt = $pdo->prepare("SELECT * FROM users WHERE Username = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['PasswordHash'])) {
        
        // --- ตรวจสอบสถานะการเปิดใช้งาน (IsActive) ---
        // ถ้าคอลัมน์ IsActive มีค่าเป็น 0 (ปิดใช้งาน) ให้แจ้งเตือนและไม่ให้ล็อคอิน
        if (isset($user['IsActive']) && $user['IsActive'] == 0) {
            $error = 'บัญชีผู้ใช้นี้ถูกระงับการใช้งาน กรุณาติดต่อเจ้าของหอพัก';
        } else {
            // ถ้าเปิดใช้งานปกติ ให้ทำงานตามเดิม
            session_regenerate_id(true);
            $_SESSION['user_id']      = $user['UserID'];
            $_SESSION['username']     = $user['Username'];
            $_SESSION['display_name'] = $user['Username'];
            $_SESSION['role']         = $user['Role'];
            $_SESSION['admin_id']     = $user['AdminID'];

            if ($user['Role'] === 'Tenant') {
                redirect('tenant_dashboard.php');
            } else {
                redirect('login.php');
            }
        }
    } else {
        $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เข้าสู่ระบบ | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body class="auth">
    <aside class="auth-art">
        <strong>HoraDorm</strong>
        <p>ดูแลทุกห้อง ทุกบิล ทุกสาขา ในที่เดียว</p>
    </aside>
    <script src="assets/scene.js?v=<?= filemtime('assets/scene.js') ?>" data-city="<?= filemtime('assets/scene3d.js') ?>" data-skip="<?= empty($error) ? '' : '1' ?>"></script>
    <main class="auth-form">
        <div class="login-card">
            <!-- โลโก้ -->
            <div class="logo-wrap">
                <h1 class="logo-title">เข้าสู่ระบบ</h1>
                <div class="logo-subtitle">ระบบจัดการหอพักครบวงจร</div>
            </div>

            <!-- แจ้งเตือน -->
            <?php if ($error): ?>
                <div class="alert alert-error">
                    <span><?= htmlspecialchars($error) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($success && !$error): ?>
                <div class="alert alert-success">
                    <span><?= htmlspecialchars($success) ?></span>
                </div>
            <?php endif; ?>

            <!-- ฟอร์ม -->
            <form method="POST">
                <div class="form-group">
                    <label class="form-label">ชื่อผู้ใช้</label>
                    <div class="input-wrap">
                        <input type="text" name="user_id" class="form-input"
                               placeholder="กรอกชื่อผู้ใช้ของคุณ" required autofocus>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">รหัสผ่าน</label>
                    <div class="input-wrap">
                        <input type="password" id="password" name="password" class="form-input"
                               placeholder="กรอกรหัสผ่าน" required>
                        <button type="button" class="toggle-pwd" onclick="togglePassword(this)">แสดง</button>
                    </div>
                </div>

                <button type="submit" class="btn-submit">เข้าสู่ระบบ</button>
            </form>

            <div class="footer-text">
                ยังไม่มีบัญชี? <a href="register.php">สมัครสมาชิกฟรี</a>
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