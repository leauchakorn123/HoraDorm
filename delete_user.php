<?php
require 'config.php';
require 'ui.php';
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['delete_id']) || isset($_POST['ids']))) {
    // ปุ่มลบรายคนส่ง delete_id มา ให้ลบเฉพาะคนนั้น แม้จะมีคนอื่นถูกติ๊กอยู่
    $ids = isset($_POST['delete_id']) ? [$_POST['delete_id']] : $_POST['ids'];

    if (is_array($ids) && count($ids) > 0) {
        try {
            // สร้าง Placeholder สำหรับคำสั่ง IN (?, ?, ?)
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            
            // จำชื่อไฟล์เอกสารไว้ลบหลังจากลบบัญชีสำเร็จ (แถวในตาราง documents ถูกลบตามบัญชีเอง)
            $stmt = $pdo->prepare("SELECT d.FileName FROM documents d JOIN users u ON u.UserID = d.UserID WHERE u.UserID IN ($placeholders) AND u.AdminID = ?");
            $stmt->execute(array_merge($ids, [$_SESSION['admin_id']]));
            $files = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("SELECT UserID FROM users WHERE UserID IN ($placeholders) AND AdminID = ?");
            $stmt->execute(array_merge($ids, [$_SESSION['admin_id']]));
            $files = array_merge($files, array_map('draftFile', $stmt->fetchAll(PDO::FETCH_COLUMN)));

            // ลบเฉพาะ User ที่มี ID ตรงกับที่เลือก และอยู่ภายใต้ Admin คนนี้
            $stmt = $pdo->prepare("DELETE FROM users WHERE UserID IN ($placeholders) AND AdminID = ?");
            
            // รวม Array ของ ID เข้ากับ AdminID เพื่อ Execute
            $params = array_merge($ids, [$_SESSION['admin_id']]);
            $stmt->execute($params);

            $deletedCount = $stmt->rowCount();
            if ($deletedCount > 0) {
                deleteDocumentFiles($files);
                $_SESSION['flash_success'] = "ลบบัญชีผู้ใช้สำเร็จจำนวน {$deletedCount} รายการ";
            } else {
                $_SESSION['flash_error'] = "ไม่พบผู้ใช้ที่ต้องการลบ หรือคุณไม่มีสิทธิ์ลบ";
            }
        } catch (Exception $e) {
            $_SESSION['flash_error'] = errorText($e);
        }
    } else {
        $_SESSION['flash_error'] = 'กรุณาเลือกผู้ใช้ที่ต้องการลบอย่างน้อย 1 คน';
    }
}

redirect('dashboard.php');
?>