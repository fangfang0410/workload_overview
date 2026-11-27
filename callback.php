<?php
ini_set('session.cookie_path', '/research_mednu/');
ini_set('session.cookie_samesite', 'Lax');
session_start();

require_once __DIR__ . '/config.php';

// 1. รับค่า
$username = $_POST['username'] ?? null;
$token = $_POST['token'] ?? null;

$client_id = $sso_client_id;

if (!$username || !$token) {
    header("Location: /helpdesk/login.php");
    exit();
}

// 2. ตรวจสอบ Token กับ API
$api_url = $sso_api_base_url . "?username=" . urlencode($username) . "&client_id=" . $client_id;
$caBundle = __DIR__ . '/certs/cacert.pem';
if (!is_readable($caBundle)) {
    error_log('SSO CA bundle is missing or unreadable');
    http_response_code(503);
    echo 'ไม่สามารถตรวจสอบการเข้าสู่ระบบได้ในขณะนี้ กรุณาติดต่อผู้ดูแลระบบ';
    exit();
}

$curl = curl_init();
curl_setopt_array($curl, array(
    CURLOPT_URL => $api_url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_CAINFO => $caBundle,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => array(
        "Authorization: Bearer $token"
    ),
));

$response = curl_exec($curl);
$http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
$curl_errno = curl_errno($curl);
$curl_error = curl_error($curl);
curl_close($curl);

// 3. ตรวจสอบผลลัพธ์
if ($response !== false && $http_code === 200) {
    $result = json_decode($response, true);
    
    // ดึงชื่อ-นามสกุล
    $firstName = $result[0]['firstName'] ?? '';
    $lastName  = $result[0]['lastName']  ?? '';
    $fullname  = trim($firstName . " " . $lastName);
    
    if (empty($fullname)) { $fullname = $username; }

    // --- บันทึกข้อมูลลง Session ---
    $_SESSION['username'] = $username;
    $_SESSION['fullname'] = $fullname;

    // บังคับให้เขียน Session ลงไฟล์ทันทีก่อนหน้าจอจะเปลี่ยน
    session_write_close(); 

    // เปลี่ยนหน้าไป index.php ทันที
    header("Location: index.php");
    exit();

} else {
    error_log("SSO verification failed: HTTP $http_code, cURL $curl_errno: $curl_error");
    http_response_code($http_code === 401 || $http_code === 403 ? 401 : 502);
    echo '<h3>ไม่สามารถตรวจสอบการเข้าสู่ระบบได้</h3>';
    echo '<p>กรุณา<a href="login.php">เข้าสู่ระบบใหม่</a> หากยังพบปัญหาให้ติดต่อผู้ดูแลระบบ</p>';
    exit();
}
?>
