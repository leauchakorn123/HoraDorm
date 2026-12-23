<?php
require 'config.php';

forgetLogin(); // ลืมเครื่องนี้ และหยุดส่งแจ้งเตือนมาที่เครื่องนี้
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();
redirect('login.php?out=1'); // ให้หน้าเข้าสู่ระบบเล่นฉากถอยออกจากตึก
?>