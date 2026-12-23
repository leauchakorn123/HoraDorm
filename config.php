<?php
// รายละเอียดข้อผิดพลาดเก็บลง log ของ PHP ไม่แสดงให้ผู้ใช้เห็น
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// บันทึกลง log แล้วคืนข้อความกลางๆ ไว้แสดงบนหน้าเว็บ
function errorText($e) {
    error_log($e);
    return 'เกิดข้อผิดพลาด กรุณาลองใหม่';
}

// ข้อผิดพลาดที่ไม่มีใครดักไว้ แสดงหน้าสั้นๆ แทนหน้าว่าง
function showErrorPage($e) {
    $message = errorText($e);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    exit('<!DOCTYPE html><html lang="th"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>เกิดข้อผิดพลาด | HoraDorm</title>'
        . '<body style="display:grid;place-content:center;min-height:90vh;margin:0;padding:20px;font-family:Kanit,Tahoma,sans-serif;text-align:center;color:#221a35;background:#faf7ff">'
        . "<h1>$message</h1><p>ถ้ายังพบปัญหา กรุณาติดต่อผู้ดูแลระบบ</p><p><a href=\"login.php\" style=\"color:#6d28d9\">กลับหน้าแรก</a></p></body></html>");
}
set_exception_handler('showErrorPage');

// เปิดผ่าน HTTPS อยู่หรือไม่ (โฮสต์บางที่รับ HTTPS ไว้ข้างหน้าแล้วส่งต่อมาเป็น HTTP)
function isHttps() {
    return ($_SERVER['HTTPS'] ?? 'off') !== 'off' || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function startSession($readOnly = false) {
    session_start([
        'read_and_close' => $readOnly,
        'cookie_httponly' => true,     // สคริปต์ในหน้าเว็บอ่าน cookie ไม่ได้
        'cookie_samesite' => 'Lax',    // เว็บอื่นส่งฟอร์มมาในชื่อผู้ใช้ไม่ได้
        'cookie_secure' => isHttps(),  // เปิดผ่าน HTTPS แล้ว cookie จะไม่ถูกส่งทาง HTTP ธรรมดา
    ]);
}
// คำขออัปเดตอัตโนมัติ (app.js) อ่าน session อย่างเดียว จะได้ไม่ลบข้อความแจ้งเตือนหรือสลับสาขาของหน้าที่เปิดอยู่
// cron_notify.php ไม่ใช้ session
if (!defined('NO_SESSION')) startSession(isset($_SERVER['HTTP_X_LIVE']));
date_default_timezone_set('Asia/Bangkok');

$host = 'localhost';
$dbname = 'dormitory_app';
$username = 'root';
$password = '4127';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    showErrorPage($e);
}

// ---------- จำการเข้าสู่ระบบ และตัดเครื่องเก่าเมื่อรหัสผ่านเปลี่ยน ----------
const REMEMBER_COOKIE = 'hd_remember';
const REMEMBER_DAYS = 30;

// ลายนิ้วมือของรหัสผ่านชุดปัจจุบัน เมื่อรหัสเปลี่ยน (เช่น เปลี่ยนผู้เช่าห้องนี้) ทุกเครื่องที่ล็อกอินด้วยรหัสเดิมจะใช้ต่อไม่ได้
function passStamp($hash) {
    return substr(hash('sha256', (string)$hash), 0, 16);
}

function rememberCookie($value, $expires) {
    if (headers_sent()) return;
    setcookie(REMEMBER_COOKIE, $value, ['expires' => $expires, 'path' => session_get_cookie_params()['path'] ?: '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => isHttps()]);
}

// เข้าสู่ระบบสำเร็จ: $role คือ Admin หรือ Tenant, $account คือแถวจากตาราง admin หรือ users
function startLogin($role, $account, $remember = false, $loginKey = null) {
    session_regenerate_id(true);
    $_SESSION = $role === 'Admin' ? [
        'admin_id' => $account['AdminID'],
        'admin_name' => trim(($account['Title'] ?? '') . ' ' . $account['FirstName'] . ' ' . $account['LastName']),
        'admin_userid' => $account['UserID'],
        'role' => 'Admin',
    ] : [
        'user_id' => $account['UserID'],
        'username' => $account['Username'],
        'display_name' => $account['Username'],
        'role' => $account['Role'],
        'admin_id' => $account['AdminID'],
    ];
    $_SESSION['pass_stamp'] = passStamp($account['PasswordHash']);
    $_SESSION['login_key'] = $loginKey ?? bin2hex(random_bytes(12)); // ใช้ผูกเครื่องที่รับแจ้งเตือนกับการล็อกอินครั้งนี้
    if ($remember) {
        if ($role === 'Tenant' && !empty($account['MustChangePassword'])) $_SESSION['remember_wanted'] = true; // จำหลังตั้งรหัสใหม่แล้ว
        else rememberDevice();
    }
}

// จำเครื่องนี้ไว้ 30 วัน cookie เก็บแค่รหัสสุ่ม ฐานข้อมูลเก็บแบบ hash
function rememberDevice() {
    global $pdo;
    $admin = $_SESSION['role'] === 'Admin';
    $validator = random_bytes(32);
    $pdo->prepare("DELETE FROM remember_tokens WHERE Selector = ? OR ExpiresAt < NOW()")->execute([$_SESSION['login_key']]);
    $pdo->prepare("INSERT INTO remember_tokens (Selector, ValidatorHash, Role, OwnerID, PassStamp, ExpiresAt) VALUES (?, ?, ?, ?, ?, NOW() + INTERVAL " . REMEMBER_DAYS . " DAY)")
        ->execute([$_SESSION['login_key'], hash('sha256', $validator), $admin ? 'Admin' : 'Tenant', $admin ? $_SESSION['admin_id'] : $_SESSION['user_id'], $_SESSION['pass_stamp']]);
    rememberCookie($_SESSION['login_key'] . ':' . bin2hex($validator), time() + REMEMBER_DAYS * 86400);
    unset($_SESSION['remember_wanted']);
}

// session หมดอายุแต่เครื่องนี้จำไว้ ล็อกอินให้เอง ถ้ารหัสผ่านยังเป็นชุดเดิมและบัญชียังเปิดอยู่
function restoreLogin() {
    global $pdo;
    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!is_string($cookie) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $m)) return rememberCookie('', time() - 3600);
    $stmt = $pdo->prepare("SELECT * FROM remember_tokens WHERE Selector = ? AND ExpiresAt > NOW()");
    $stmt->execute([$m[1]]);
    $token = $stmt->fetch();
    if (!$token || !hash_equals($token['ValidatorHash'], hash('sha256', hex2bin($m[2])))) return rememberCookie('', time() - 3600);
    $stmt = $pdo->prepare($token['Role'] === 'Admin' ? "SELECT *, 1 AS IsActive FROM admin WHERE AdminID = ?" : "SELECT * FROM users WHERE UserID = ?");
    $stmt->execute([$token['OwnerID']]);
    $account = $stmt->fetch();
    // บัญชีถูกลบหรือรหัสผ่านเปลี่ยน ลบทิ้ง ส่วนบัญชีที่ถูกปิดชั่วคราว เก็บไว้ใช้ต่อเมื่อเปิดอีกครั้ง
    if (!$account || !hash_equals(passStamp($account['PasswordHash']), $token['PassStamp'])) {
        $pdo->prepare("DELETE FROM remember_tokens WHERE Selector = ?")->execute([$token['Selector']]);
        return rememberCookie('', time() - 3600);
    }
    if (!$account['IsActive']) return;
    startLogin($token['Role'], $account, false, $token['Selector']);
    // ใช้อยู่เรื่อยๆ ก็ต่ออายุให้ (วันละครั้งพอ)
    if (strtotime($token['ExpiresAt']) < time() + (REMEMBER_DAYS - 1) * 86400) {
        $pdo->prepare("UPDATE remember_tokens SET ExpiresAt = NOW() + INTERVAL " . REMEMBER_DAYS . " DAY WHERE Selector = ?")->execute([$token['Selector']]);
        rememberCookie($cookie, time() + REMEMBER_DAYS * 86400);
    }
}

// ออกจากระบบ: ลืมเครื่องนี้ และหยุดส่งแจ้งเตือนมาที่เครื่องนี้
function forgetLogin() {
    global $pdo;
    $cookie = $_COOKIE[REMEMBER_COOKIE] ?? '';
    $keys = array_unique(array_filter([$_SESSION['login_key'] ?? '', is_string($cookie) ? explode(':', $cookie)[0] : ''], fn($key) => is_string($key) && preg_match('/^[a-f0-9]{24}$/', $key)));
    if ($keys) {
        $in = implode(',', array_fill(0, count($keys), '?'));
        $pdo->prepare("DELETE FROM remember_tokens WHERE Selector IN ($in)")->execute(array_values($keys));
        $pdo->prepare("DELETE FROM push_subscriptions WHERE LoginKey IN ($in)")->execute(array_values($keys));
    }
    if (isset($_COOKIE[REMEMBER_COOKIE])) rememberCookie('', time() - 3600);
}

// บังคับออกจากระบบ แล้วบอกเหตุผลที่หน้าเข้าสู่ระบบ
function endLogin($message) {
    forgetLogin();
    $_SESSION = ['flash_error' => $message];
    if (isset($_SERVER['HTTP_X_LIVE'])) { // ให้ app.js โหลดหน้าใหม่
        http_response_code(401);
        exit;
    }
    redirect('login.php');
}

if (!defined('NO_SESSION') && !isset($_SESSION['role']) && isset($_COOKIE[REMEMBER_COOKIE])) {
    if (session_status() !== PHP_SESSION_ACTIVE) startSession(); // คำขออัปเดตอัตโนมัติเปิด session แบบอ่านอย่างเดียวไว้
    restoreLogin();
    if (isset($_SERVER['HTTP_X_LIVE'])) session_write_close();
}

// ไอคอนแอปบนหน้าจอโฮม และกุญแจรับแจ้งเตือนของเครื่องนี้ ใส่ใน <head> ทุกหน้า
// $badgePage: หน้าที่ชื่อแท็บมีจำนวนเรื่องค้างทั้งหมด ใช้ตั้งเลขบนไอคอนแอป
function pwaHead($badgePage = false, $pushPanel = false) {
    $tags = [
        '<link rel="manifest" href="manifest.json">',
        '<meta name="theme-color" content="#6d28d9">',
        '<link rel="icon" type="image/png" sizes="48x48" href="assets/icons/favicon-48.png">',
        '<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">',
        '<meta name="mobile-web-app-capable" content="yes">',
        '<meta name="apple-mobile-web-app-capable" content="yes">',
        '<meta name="apple-mobile-web-app-title" content="HoraDorm">',
    ];
    if (isLoggedIn() && isset($_SESSION['login_key'], $_SESSION['pass_stamp'])) {
        require_once __DIR__ . '/push.php';
        try {
            $key = pushConfig()['public'];
            $sync = substr(hash('sha256', $_SESSION['login_key'] . $_SESSION['pass_stamp'] . $key), 0, 16); // เปลี่ยนเมื่อต้องส่งที่อยู่เครื่องนี้ให้เว็บใหม่
            $tags[] = '<meta name="hd-push" content="' . $key . '" data-sync="' . $sync . '" data-role="' . (isAdmin() ? 'owner' : 'tenant') . '">';
        } catch (Throwable $e) {
            error_log('Push config: ' . $e->getMessage());
            $tags[] = '<meta name="hd-push" content="" data-error="config" data-role="' . (isAdmin() ? 'owner' : 'tenant') . '">';
        }
    }
    if ($badgePage) $tags[] = '<meta name="hd-badge">';
    if ($badgePage || $pushPanel) $tags[] = '<meta name="hd-push-panel">'; // หน้าที่มีปุ่มการแจ้งเตือน
    return implode("\n    ", $tags);
}

function redirect($url) {
    header("Location: $url");
    exit;
}

function isLoggedIn() {
    return isset($_SESSION['role']);
}

function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'Admin';
}

function isTenant() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'Tenant';
}

function isStaff() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'Staff';
}

function isTechnician() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'Technician';
}

function requireLogin() {
    if (!isLoggedIn()) redirect('login.php');
    if (isTenant()) requireTenant();
    elseif (isAdmin()) requireAdmin();
}

function requireAdmin() {
    global $pdo;
    if (!isAdmin()) redirect('login.php');
    // บัญชีถูกลบหรือรหัสผ่านถูกเปลี่ยน ต้องเข้าสู่ระบบใหม่
    $stmt = $pdo->prepare("SELECT PasswordHash FROM admin WHERE AdminID = ?");
    $stmt->execute([$_SESSION['admin_id']]);
    $hash = $stmt->fetchColumn();
    if ($hash === false || !hash_equals(passStamp($hash), (string)($_SESSION['pass_stamp'] ?? ''))) endLogin('กรุณาเข้าสู่ระบบใหม่');
}

function requireTenant() {
    global $pdo;
    if (!isTenant()) redirect('login.php');

    // ตรวจกับฐานข้อมูลทุกครั้ง ปิดบัญชีแล้วต้องใช้ต่อไม่ได้ทันที
    $stmt = $pdo->prepare("SELECT IsActive, MustChangePassword, PasswordHash FROM users WHERE UserID = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || !$user['IsActive']) {
        if (isset($_SERVER['HTTP_X_LIVE'])) { // ให้ app.js โหลดหน้าใหม่ แล้วค่อยออกจากระบบ
            http_response_code(401);
            exit;
        }
        $_SESSION = ['flash_error' => 'บัญชีผู้ใช้นี้ถูกระงับการใช้งาน กรุณาติดต่อเจ้าของหอพัก'];
        redirect('login.php');
    }
    // รหัสผ่านถูกเปลี่ยน เช่น เปลี่ยนผู้เช่าห้องนี้ เครื่องที่ล็อกอินด้วยรหัสเดิมต้องออกจากระบบ
    if (!hash_equals(passStamp($user['PasswordHash']), (string)($_SESSION['pass_stamp'] ?? ''))) endLogin('รหัสผ่านของบัญชีนี้ถูกเปลี่ยน กรุณาเข้าสู่ระบบใหม่');
    // ยังใช้รหัสเริ่มต้นอยู่ ต้องตั้งรหัสใหม่ก่อน
    if ($user['MustChangePassword'] && basename($_SERVER['SCRIPT_NAME']) !== 'tenant_password.php') redirect('tenant_password.php');
}

// เลขบัตรประชาชน: เก็บแบบไม่มีขีดและเว้นวรรค
function cleanNationalId($value) {
    return strtoupper(preg_replace('/[\s-]/', '', is_string($value) ? $value : ''));
}

// ผู้เช่าต่างชาติใช้เลขหนังสือเดินทางได้ คืนข้อความผิดพลาด
function nationalIdError($id, $allowPassport = false) {
    if (preg_match('/^\d{13}$/', $id)) return '';
    if ($allowPassport && preg_match('/^(?=.*[A-Z])[A-Z0-9]{6,20}$/', $id)) return '';
    return 'เลขบัตรประชาชนต้องเป็นตัวเลข 13 หลัก' . ($allowPassport ? ' หรือเลขหนังสือเดินทาง 6 ถึง 20 ตัว' : '');
}

// แสดงแบบมีขีด ถ้าไม่ใช่หน้าแก้ไขให้ปิดตัวกลางไว้ เช่น 1-xxxx-xxxxx-12-3
function nationalIdText($id, $hide = false) {
    $id = (string)$id;
    if ($hide && strlen($id) > 4) $id = $id[0] . str_repeat('x', strlen($id) - 4) . substr($id, -3);
    return preg_replace('/^(\w)(\w{4})(\w{5})(\w{2})(\w)$/', '$1-$2-$3-$4-$5', $id);
}

function phoneDigits($phone) {
    return preg_replace('/\D/', '', (string)$phone);
}

// คืนข้อมูลสาขาที่กำลังจัดการ (หรือสาขาที่ระบุ) และตรวจว่าเป็นของ Admin คนนี้จริง
function requireBranch($pdo, $branchId = null) {
    $stmt = $pdo->prepare("SELECT * FROM branches WHERE BranchID = ? AND AdminID = ?");
    $stmt->execute([$branchId ?? $_SESSION['branch_id'] ?? 0, $_SESSION['admin_id']]);
    $branch = $stmt->fetch();
    if (!$branch) {
        unset($_SESSION['branch_id']);
        redirect('branches.php');
    }
    $_SESSION['branch_id'] = $branch['BranchID'];
    return $branch;
}

function currentUserName() {
    if (isAdmin()) return $_SESSION['admin_name'] ?? $_SESSION['admin_userid'] ?? 'Admin';
    return $_SESSION['display_name'] ?? $_SESSION['username'] ?? 'User';
}
?>