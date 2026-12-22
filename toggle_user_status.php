<?php
require 'config.php';
requireAdmin();

// สวิตช์ในแดชบอร์ด: ตั้งสถานะตามที่ส่งมาและตอบกลับเป็น JSON
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $userId = (int)($_POST['id'] ?? 0);
    $active = ($_POST['active'] ?? '') === '1' ? 1 : 0;
    try {
        $stmt = $pdo->prepare("SELECT UserID FROM users WHERE UserID = ? AND AdminID = ?");
        $stmt->execute([$userId, $_SESSION['admin_id']]);
        if (!$stmt->fetch()) {
            echo json_encode(['status' => 'error', 'message' => 'ไม่พบผู้ใช้นี้']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE users SET IsActive = ? WHERE UserID = ? AND AdminID = ?");
        $stmt->execute([$active, $userId, $_SESSION['admin_id']]);
        echo json_encode(['status' => 'success']);
    } catch (Exception $e) {
        error_log('Toggle user: ' . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'เปลี่ยนสถานะไม่สำเร็จ กรุณาลองใหม่']);
    }
    exit;
}

$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($userId > 0) {
    try {
        // สลับค่า IsActive (ถ้า 1 ให้เป็น 0, ถ้า 0 ให้เป็น 1)
        $stmt = $pdo->prepare("UPDATE users SET IsActive = 1 - IsActive WHERE UserID = ? AND AdminID = ?");
        $stmt->execute([$userId, $_SESSION['admin_id']]);
        
        $_SESSION['flash_success'] = 'อัปเดตสถานะผู้ใช้สำเร็จ';
    } catch (Exception $e) {
        $_SESSION['flash_error'] = errorText($e);
    }
}

redirect('dashboard.php');
?>