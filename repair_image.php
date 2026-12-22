<?php
// แสดงรูปแจ้งซ่อม เฉพาะผู้เช่าที่แจ้ง หรือ Admin เจ้าของสาขา
require 'config.php';
require 'ui.php';
requireLogin();

$repairId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (isAdmin()) {
    $stmt = $pdo->prepare("SELECT r.ImageFile FROM repair_requests r JOIN branches b ON b.BranchID = r.BranchID WHERE r.RepairID = ? AND b.AdminID = ?");
    $stmt->execute([$repairId, $_SESSION['admin_id']]);
} else {
    $stmt = $pdo->prepare("SELECT ImageFile FROM repair_requests WHERE RepairID = ? AND UserID = ?");
    $stmt->execute([$repairId, $_SESSION['user_id'] ?? 0]);
}
$fileName = $stmt->fetchColumn();
$path = $fileName ? REPAIR_DIR . basename($fileName) : '';

if (!$fileName || !is_file($path)) {
    http_response_code(404);
    exit('ไม่พบรูป');
}

header('Content-Type: ' . array_search(pathinfo($path, PATHINFO_EXTENSION), IMAGE_TYPES, true));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($path);
