<?php
// ตั้งค่า path ให้ตรงกับที่ระบบ med.nu.ac.th ใช้งาน
ini_set('session.cookie_path', '/research_mednu/'); 
session_start();

// ล้างค่า Session ทั้งหมด
$_SESSION = array();

// ทำลาย Cookie ของ Session ใน Browser
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

session_destroy();

// ส่งกลับหน้า Login
header("Location: login.php");
exit();
?>