<?php
// แสดงรูปสลิป เฉพาะผู้เช่าเจ้าของสลิป หรือ Admin ที่ดูแลผู้เช่าคนนั้น
require 'config.php';
requireLogin();

$paymentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (isAdmin()) {
    $stmt = $pdo->prepare("SELECT p.SlipFile FROM payments p JOIN users u ON p.UserID = u.UserID WHERE p.PaymentID = ? AND u.AdminID = ?");
    $stmt->execute([$paymentId, $_SESSION['admin_id']]);
} else {
    $stmt = $pdo->prepare("SELECT SlipFile FROM payments WHERE PaymentID = ? AND UserID = ?");
    $stmt->execute([$paymentId, $_SESSION['user_id'] ?? 0]);
}
$slip = $stmt->fetch();
$path = $slip ? __DIR__ . '/uploads/slips/' . basename($slip['SlipFile']) : '';

if (!$slip || !is_file($path)) {
    http_response_code(404);
    exit('ไม่พบรูปสลิป');
}

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . ($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($path);
