<?php
require 'config.php';
requireAdmin();
$branch = requireBranch($pdo, isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : null);

try {
    $pdo->beginTransaction();

    $defaultPassword = password_hash('password123', PASSWORD_DEFAULT);
    $role = 'Tenant'; // กำหนด Role เริ่มต้นเป็นผู้เช่า
    $count = 0;

    // สร้างให้ครบ 20 บัญชี โดยข้ามหมายเลขที่มีอยู่แล้ว (Username ห้ามซ้ำกันทุกสาขา)
    for ($i = 1; $count < 20; $i++) {
        $username = "Example" . $i;
        
        // เช็คว่ามีชื่อนี้ในระบบหรือยัง (กัน Error ซ้ำ)
        $stmt = $pdo->prepare("SELECT UserID FROM users WHERE Username = ?");
        $stmt->execute([$username]);
        
        if (!$stmt->fetch()) {
            // ถ้ายังไม่มี ให้ทำการ Insert
            $stmt = $pdo->prepare("INSERT INTO users (Username, PasswordHash, Role, AdminID, BranchID, MustChangePassword) VALUES (?, ?, ?, ?, ?, 1)");
            $stmt->execute([$username, $defaultPassword, $role, $_SESSION['admin_id'], $branch['BranchID']]);
            $count++;
        }
    }

    $pdo->commit();
    $_SESSION['flash_success'] = "สร้างบัญชีสำเร็จจำนวน {$count} รายการ ในสาขา {$branch['BranchName']} (ชื่อล่าสุด: {$username}, Password: password123)";
    
} catch (Exception $e) {
    $pdo->rollBack();
    $_SESSION['flash_error'] = errorText($e);
}

redirect('dashboard.php');
?>