<?php
session_start();

// ถ้า Login อยู่แล้ว ไม่ต้องไปหน้า SSO ให้เด้งไปหน้าหลักเลย
if (isset($_SESSION['username'])) {
    if (isset($_SESSION['role']) && ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'director' || $_SESSION['role'] === 'dept_head')) {
        header("Location: index.php");
    } else {
        header("Location: index.php");
    }
    exit();
}

require_once __DIR__ . '/config.php';

$client_id = $sso_client_id;
$redirect_uri = $sso_redirect_uri;
$sso_url = $sso_login_url;

?>

<!DOCTYPE html>
<html>
<head>
    <title>Redirecting to Med SSO...</title>
</head>
<body onload="document.getElementById('sso_form').submit();">
    <div style="text-align: center; margin-top: 50px;">
        <p>กำลังนำคุณเข้าสู่ระบบ Med SSO...</p>
        <form id="sso_form" action="<?php echo $sso_url; ?>" method="POST">
            <input type="hidden" name="client_id" value="<?php echo $client_id; ?>">
            <input type="hidden" name="redirect_uri" value="<?php echo $redirect_uri; ?>">
            <noscript>
                <p>โปรดคลิกปุ่มด้านล่างเพื่อเข้าสู่ระบบ</p>
                <button type="submit">คลิกเพื่อเข้าสู่ระบบ</button>
            </noscript>
        </form>
    </div>
</body>
</html>