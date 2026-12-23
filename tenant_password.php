<?php
require 'config.php';
require 'ui.php';
requireTenant();

$stmt = $pdo->prepare("SELECT PasswordHash, Phone, MustChangePassword FROM users WHERE UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();
$mustChange = (bool)$user['MustChangePassword']; // ยังใช้รหัสเริ่มต้นที่หอพักตั้งให้
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    if (!password_verify($current, $user['PasswordHash'])) $error = 'รหัสผ่านปัจจุบันไม่ถูกต้อง';
    elseif (strlen($new) < 8) $error = 'รหัสผ่านใหม่ต้องมีอย่างน้อย 8 ตัวอักษร';
    elseif (strlen($new) > 72) $error = 'รหัสผ่านใหม่ยาวเกินไป';
    elseif ($new !== ($_POST['confirm_password'] ?? '')) $error = 'รหัสผ่านใหม่ทั้งสองช่องไม่ตรงกัน';
    elseif (password_verify($new, $user['PasswordHash'])) $error = 'รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสเดิม';
    elseif (phoneDigits($new) !== '' && phoneDigits($new) === phoneDigits($user['Phone'])) $error = 'ห้ามใช้เบอร์โทรศัพท์เป็นรหัสผ่าน เพราะคนอื่นเดาได้';
    else {
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET PasswordHash = ?, MustChangePassword = 0 WHERE UserID = ?")->execute([$hash, $_SESSION['user_id']]);
        session_regenerate_id(true);
        // เครื่องอื่นที่ล็อกอินด้วยรหัสเดิมจะออกจากระบบเอง เครื่องนี้ใช้ต่อได้ และจำไว้ถ้าเลือกไว้ตอนล็อกอิน
        $_SESSION['pass_stamp'] = passStamp($hash);
        if (!empty($_SESSION['remember_wanted']) || isset($_COOKIE[REMEMBER_COOKIE])) rememberDevice();
        $_SESSION['flash_success'] = 'เปลี่ยนรหัสผ่านแล้ว ครั้งหน้าเข้าสู่ระบบด้วยรหัสใหม่';
        redirect('tenant_dashboard.php');
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เปลี่ยนรหัสผ่าน | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <?php if (!$mustChange): ?><a href="tenant_profile.php">← ข้อมูลบัญชี</a><?php endif; ?>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container narrow">
        <div class="page-title"><h1><?= $mustChange ? 'ตั้งรหัสผ่านของคุณ' : 'เปลี่ยนรหัสผ่าน' ?></h1></div>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <div class="card">
            <?php if ($mustChange): ?><p class="form-lead">หอพักเพิ่งสร้างหรือแก้ไขข้อมูลบัญชีของคุณ กรุณาตั้งรหัสใหม่ที่มีแต่คุณรู้ก่อนใช้งาน</p><?php endif; ?>
            <form method="POST">
                <input type="text" name="username" value="<?= htmlspecialchars($_SESSION['username'] ?? '') ?>" autocomplete="username" hidden>
                <div class="form-group">
                    <label class="form-label" for="current_password"><?= $mustChange ? 'รหัสที่ใช้เข้าสู่ระบบตอนนี้' : 'รหัสผ่านปัจจุบัน' ?></label>
                    <input type="password" name="current_password" id="current_password" class="form-input" autocomplete="current-password" required autofocus>
                </div>
                <div class="form-group">
                    <label class="form-label" for="new_password">รหัสผ่านใหม่ (อย่างน้อย 8 ตัวอักษร)</label>
                    <input type="password" name="new_password" id="new_password" class="form-input" minlength="8" maxlength="72" autocomplete="new-password" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="confirm_password">พิมพ์รหัสผ่านใหม่อีกครั้ง</label>
                    <input type="password" name="confirm_password" id="confirm_password" class="form-input" minlength="8" maxlength="72" autocomplete="new-password" required>
                </div>
                <button type="submit" class="btn-submit">บันทึกรหัสผ่านใหม่</button>
            </form>
        </div>
    </main>
</body>
</html>
