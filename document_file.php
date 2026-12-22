<?php
// ส่งไฟล์เอกสาร PDF เฉพาะผู้เช่าเจ้าของเอกสาร หรือ Admin ที่ดูแลผู้เช่าคนนั้น
require 'config.php';
require 'ui.php';
requireLogin();

$documentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (isAdmin() && isset($_GET['draft'])) { // ร่างสัญญาที่ยืนยันแล้ว รอส่ง
    $stmt = $pdo->prepare("SELECT CONCAT('draft-', u.UserID, '.pdf') AS FileName, CONCAT('สัญญาเช่า-', u.Username, '.pdf') AS OriginalName FROM users u JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.UserID = ? AND u.AdminID = ? AND c.DraftHash IS NOT NULL");
    $stmt->execute([(int)$_GET['draft'], $_SESSION['admin_id']]);
} elseif (isAdmin()) {
    $stmt = $pdo->prepare("SELECT d.FileName, d.OriginalName FROM documents d JOIN users u ON u.UserID = d.UserID WHERE d.DocumentID = ? AND u.AdminID = ?");
    $stmt->execute([$documentId, $_SESSION['admin_id']]);
} else {
    $stmt = $pdo->prepare("SELECT FileName, OriginalName FROM documents WHERE DocumentID = ? AND UserID = ?");
    $stmt->execute([$documentId, $_SESSION['user_id'] ?? 0]);
}
$document = $stmt->fetch();
$path = $document ? DOC_DIR . basename($document['FileName']) : '';

if (!$document || !is_file($path)) {
    http_response_code(404);
    exit('ไม่พบเอกสาร');
}

$disposition = isset($_GET['download']) ? 'attachment' : 'inline';
header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header("Content-Disposition: $disposition; filename=\"document-$documentId.pdf\"; filename*=UTF-8''" . rawurlencode($document['OriginalName']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
