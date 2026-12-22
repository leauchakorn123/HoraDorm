<?php
require 'config.php';
requireAdmin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $newRoomNumber = isset($_POST['room_number']) ? trim($_POST['room_number']) : '';

    if ($userId <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'ข้อมูลไม่ครบถ้วน']);
        exit;
    }

    try {
        // อัปเดตข้อมูลห้องพัก
        $stmt = $pdo->prepare("UPDATE users SET RoomNumber = ? WHERE UserID = ? AND AdminID = ?");
        $stmt->execute([$newRoomNumber, $userId, $_SESSION['admin_id']]);

        echo json_encode(['status' => 'success', 'message' => 'อัปเดตห้องพักสำเร็จ']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => errorText($e)]);
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
}
?>