<?php
require 'config.php';
require 'ui.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$branch = requireBranch($pdo, $branchId);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $water = moneyInput($_POST['water_rate'] ?? null);
    $electric = moneyInput($_POST['electric_rate'] ?? null);
    $lateFee = moneyInput($_POST['late_fee'] ?? null);
    $dueDay = (int)($_POST['due_day'] ?? 0);
    if ($water === null || $electric === null || $lateFee === null) $error = 'อัตราและค่าปรับต้องเป็นตัวเลขตั้งแต่ 0 ขึ้นไป';
    elseif ($dueDay < 1 || $dueDay > 28) $error = 'วันครบกำหนดต้องอยู่ระหว่างวันที่ 1 ถึง 28';
    else {
        $pdo->prepare("UPDATE branches SET WaterRate = ?, ElectricRate = ?, DueDay = ?, LateFeeRate = ?, LateFeeDaily = ? WHERE BranchID = ? AND AdminID = ?")
            ->execute([$water, $electric, $dueDay, $lateFee, ($_POST['late_type'] ?? '') === 'daily' ? 1 : 0, $branchId, $_SESSION['admin_id']]);
        $_SESSION['flash_success'] = 'บันทึกการตั้งค่าบิลสาขา ' . $branch['BranchName'] . ' แล้ว';
        redirect('branches.php');
    }
}

$form = $_POST + ['water_rate' => $branch['WaterRate'], 'electric_rate' => $branch['ElectricRate'], 'due_day' => $branch['DueDay'], 'late_fee' => $branch['LateFeeRate'], 'late_type' => $branch['LateFeeDaily'] ? 'daily' : 'once'];
$value = fn($key) => htmlspecialchars(is_array($form[$key]) ? '' : (string)$form[$key]);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ตั้งค่าบิล | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="branches.php">← กลับหน้าสาขา</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container narrow">
        <div class="page-title"><h1>ตั้งค่าบิล</h1><p>สาขา <strong><?= htmlspecialchars($branch['BranchName']) ?></strong></p></div>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST" class="card">
            <p class="form-lead">ใช้เป็นค่าเริ่มต้นของบิลใหม่ บิลที่ออกไปแล้วไม่เปลี่ยน</p>
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label" for="water_rate">ค่าน้ำ (บาท/หน่วย)</label>
                    <input type="number" step="0.01" min="0" name="water_rate" id="water_rate" class="form-input" value="<?= $value('water_rate') ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="electric_rate">ค่าไฟ (บาท/หน่วย)</label>
                    <input type="number" step="0.01" min="0" name="electric_rate" id="electric_rate" class="form-input" value="<?= $value('electric_rate') ?>" required>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="due_day">ครบกำหนดชำระทุกวันที่ (1–28)</label>
                <input type="number" min="1" max="28" name="due_day" id="due_day" class="form-input" value="<?= $value('due_day') ?>" required>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label" for="late_fee">ค่าปรับชำระช้า (บาท)</label>
                    <input type="number" step="0.01" min="0" name="late_fee" id="late_fee" class="form-input" value="<?= $value('late_fee') ?>" required>
                    <p class="form-note">ใส่ 0 ถ้าไม่คิดค่าปรับ</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="late_type">วิธีคิดค่าปรับ</label>
                    <select name="late_type" id="late_type" class="form-input">
                        <option value="once">ครั้งเดียวต่อบิล</option>
                        <option value="daily" <?= $form['late_type'] === 'daily' ? 'selected' : '' ?>>คิดทุกวันที่เกินกำหนด</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn-submit">บันทึกการตั้งค่า</button>
        </form>
    </main>
</body>
</html>
