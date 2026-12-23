<?php
// ลงทะเบียนหรือยกเลิกการรับแจ้งเตือนของเครื่องนี้ เรียกจาก app.js และ sw.js
require 'config.php';
require 'push.php';
header('Content-Type: application/json; charset=utf-8');

// ต้องมี header นี้ เว็บอื่นจึงส่งมาแทนผู้ใช้ไม่ได้
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_HD_PUSH'] ?? '') !== '1') {
    http_response_code(400);
    exit('{"ok":false}');
}
if (isTenant()) requireTenant();
elseif (isAdmin()) requireAdmin();
else {
    http_response_code(401);
    exit('{"ok":false}');
}
$role = $_SESSION['role'];
$ownerId = $role === 'Admin' ? (int)$_SESSION['admin_id'] : (int)$_SESSION['user_id'];

$input = json_decode(file_get_contents('php://input', false, null, 0, 8192), true);
$endpoint = is_array($input) && is_string($input['endpoint'] ?? null) ? $input['endpoint'] : '';
$parts = parse_url($endpoint);
// รับเฉพาะที่อยู่ของระบบแจ้งเตือนจริง กันใช้เซิร์ฟเวอร์นี้ยิงไปที่อื่น
$known = '/(^|\.)(fcm\.googleapis\.com|android\.googleapis\.com|push\.apple\.com|push\.services\.mozilla\.com|notify\.windows\.com)$/';
if (strlen($endpoint) > 1000 || ($parts['scheme'] ?? '') !== 'https' || !preg_match($known, strtolower($parts['host'] ?? '')) || isset($parts['user']) || isset($parts['port'])) {
    http_response_code(422);
    exit('{"ok":false}');
}
$hash = hash('sha256', $endpoint);

if (!empty($input['remove'])) {
    $pdo->prepare("DELETE FROM push_subscriptions WHERE EndpointHash = ? AND Role = ? AND OwnerID = ?")->execute([$hash, $role, $ownerId]);
    exit('{"ok":true}');
}

$p256dh = b64urlDecode($input['keys']['p256dh'] ?? '');
$auth = b64urlDecode($input['keys']['auth'] ?? '');
if ($p256dh === false || strlen($p256dh) !== 65 || $p256dh[0] !== "\x04" || $auth === false || strlen($auth) !== 16 || !pushPublicKey($p256dh)) {
    http_response_code(422);
    exit('{"ok":false}');
}

// เครื่องเดิมที่เคยเป็นของคนอื่น (เช่นผู้เช่าเก่า) ย้ายมาเป็นของคนที่ล็อกอินอยู่
$pdo->prepare("INSERT INTO push_subscriptions (EndpointHash, Endpoint, P256dh, Auth, Role, OwnerID, LoginKey, PassStamp) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE Endpoint = VALUES(Endpoint), P256dh = VALUES(P256dh), Auth = VALUES(Auth), Role = VALUES(Role), OwnerID = VALUES(OwnerID), LoginKey = VALUES(LoginKey), PassStamp = VALUES(PassStamp), UpdatedAt = NOW()")
    ->execute([$hash, $endpoint, b64url($p256dh), b64url($auth), $role, $ownerId, $_SESSION['login_key'] ?? '', $_SESSION['pass_stamp'] ?? '']);

// เก็บไว้ไม่เกิน 10 เครื่องต่อบัญชี
$stmt = $pdo->prepare("SELECT SubscriptionID FROM push_subscriptions WHERE Role = ? AND OwnerID = ? ORDER BY UpdatedAt DESC, SubscriptionID DESC LIMIT 1000 OFFSET " . PUSH_MAX_DEVICES);
$stmt->execute([$role, $ownerId]);
if ($old = $stmt->fetchAll(PDO::FETCH_COLUMN)) $pdo->exec('DELETE FROM push_subscriptions WHERE SubscriptionID IN (' . implode(',', array_map('intval', $old)) . ')');
exit('{"ok":true}');
