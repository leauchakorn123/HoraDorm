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

// คำขออัปเดตอัตโนมัติ (app.js) อ่าน session อย่างเดียว จะได้ไม่ลบข้อความแจ้งเตือนหรือสลับสาขาของหน้าที่เปิดอยู่
session_start([
    'read_and_close' => isset($_SERVER['HTTP_X_LIVE']),
    'cookie_httponly' => true,  // สคริปต์ในหน้าเว็บอ่าน cookie ไม่ได้
    'cookie_samesite' => 'Lax', // เว็บอื่นส่งฟอร์มมาในชื่อผู้ใช้ไม่ได้
]);
date_default_timezone_set('Asia/Bangkok');

$host = 'localhost';
$dbname = 'dormitory_system';
$username = 'root';
$password = '4127';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    showErrorPage($e);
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
}

function requireAdmin() {
    if (!isAdmin()) redirect('login.php');
}

function requireTenant() {
    global $pdo;
    if (!isTenant()) redirect('login.php');

    // ตรวจกับฐานข้อมูลทุกครั้ง ปิดบัญชีแล้วต้องใช้ต่อไม่ได้ทันที
    $stmt = $pdo->prepare("SELECT IsActive, MustChangePassword FROM users WHERE UserID = ?");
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