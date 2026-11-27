<?php
// ==========================================
// ตัวอย่างไฟล์ตั้งค่าระบบ (คัดลอกเป็น config.php แล้วใส่ค่าจริง)
// ==========================================

// 1. การตั้งค่าการเชื่อมต่อฐานข้อมูล SQL Server (หลัก)
$serverName = "YOUR_SQLSERVER_HOST";
$database   = "YOUR_SQLSERVER_DB";
$username   = "YOUR_SQLSERVER_USER";
$password   = "YOUR_SQLSERVER_PASSWORD";

// 2. การตั้งค่าการเชื่อมต่อฐานข้อมูล MySQL (Helpdesk)
$helpdeskServer = "YOUR_MYSQL_HOST";
$helpdeskDB     = "YOUR_MYSQL_DB";
$helpdeskUser   = "YOUR_MYSQL_USER";
$helpdeskPass   = "YOUR_MYSQL_PASSWORD";

// 3. การตั้งค่าระบบ Med SSO
$sso_client_id    = "YOUR_SSO_CLIENT_ID";
$sso_redirect_uri = "https://example.com/workload_overview/callback.php";
$sso_login_url    = "https://sso.example.com/medsso/login";
$sso_api_base_url = "https://sso.example.com/medsso/api/Hr/GetPersonal";

// 4. รายชื่อพนักงานในระบบ Workload Overview
$employees = [
    ['id' => 1, 'name' => 'พนักงาน ตัวอย่าง 1', 'username' => 'user1'],
    ['id' => 2, 'name' => 'พนักงาน ตัวอย่าง 2', 'username' => 'user2'],
];
?>
