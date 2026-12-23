<?php
// ลงทะเบียนหรือยกเลิกการรับแจ้งเตือนของเครื่องนี้ เรียกจาก app.js และ sw.js
require 'config.php';
require 'ui.php';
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

// ปุ่มส่งทดสอบ: ส่งถึงเครื่องนี้เครื่องเดียว แล้วบอกผลว่าติดที่ไหน
if (!empty($input['test'])) {
    if (!function_exists('curl_multi_init') || !function_exists('openssl_pkey_derive')) exit('{"ok":false,"reason":"php"}');
    if (time() - ($_SESSION['push_test_at'] ?? 0) < 10) {
        http_response_code(429);
        exit('{"ok":false,"reason":"wait"}');
    }
    $device = null;
    foreach (pushDevices($pdo, $role, [$ownerId])[$ownerId] ?? [] as $row) if (hash_equals($row['EndpointHash'], $hash)) $device = $row;
    if (!$device) exit('{"ok":false,"reason":"missing"}');
    $_SESSION['push_test_at'] = time();
    $home = $role === 'Admin' ? 'branches.php' : 'tenant_dashboard.php';
    $code = sendPushes($pdo, [[$device, ['title' => 'ทดสอบการแจ้งเตือน', 'body' => 'ถ้าเห็นข้อความนี้ แปลว่าเครื่องนี้รับแจ้งเตือนจาก HoraDorm ได้แล้ว', 'url' => $home, 'tag' => 'hd-test',
        'badge' => $role === 'Admin' ? ownerTodoCount($pdo, $ownerId) : tenantTodoCount($pdo, $ownerId)]]])[0] ?? null;
    $reason = match (true) {
        $code === null => 'config',
        $code >= 200 && $code < 300 => '',
        $code === 0 => 'network',
        in_array($code, [404, 410], true) => 'expired',
        in_array($code, [401, 403], true) => 'vapid',
        default => 'service',
    };
    exit(json_encode(['ok' => $reason === '', 'reason' => $reason, 'code' => (int)$code]));
}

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
