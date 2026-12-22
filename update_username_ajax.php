<?php
require 'config.php';
requireAdmin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $newUsername = isset($_POST['username']) ? trim($_POST['username']) : '';

    if ($userId <= 0 || empty($newUsername)) {
        echo json_encode(['status' => 'error', 'message' => 'ข้อมูลไม่ครบถ้วน']);
        exit;
    }

    try {
        // 1. ตรวจสอบว่าซ้ำกับคนอื่นไหม
        $stmt = $pdo->prepare("SELECT UserID FROM users WHERE Username = ? AND UserID != ?");
        $stmt->execute([$newUsername, $userId]);
        if ($stmt->fetch()) {
            echo json_encode(['status' => 'error', 'message' => 'Username นี้ถูกใช้งานแล้ว']);
            exit;
        }

        // 2. อัปเดตข้อมูล
        $stmt = $pdo->prepare("UPDATE users SET Username = ? WHERE UserID = ? AND AdminID = ?");
        $stmt->execute([$newUsername, $userId, $_SESSION['admin_id']]);

        echo json_encode(['status' => 'success', 'message' => 'อัปเดต Username สำเร็จ']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => errorText($e)]);
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
}
?>