<?php
ini_set('session.cookie_path', '/research_mednu/');
ini_set('session.cookie_samesite', 'Lax');
session_start();

// หากมีการกดปุ่ม Logout
if (isset($_GET['action']) && $_GET['action'] == 'logout') {
    session_destroy();
    // ** เปลี่ยน URL ตรงนี้ให้เด้งกลับไปหน้า Login SSO ของระบบคุณ **
    header("Location: login.php"); 
    exit;
}

// เช็คว่าผ่านหน้า SSO login มาหรือยัง (สมมติว่า SSO เซ็ต session ชื่อ userLogin หรือ username)
// คุณสามารถเปลี่ยนชื่อ $_SESSION['...'] ด้านล่างให้ตรงกับระบบ SSO ของคุณได้เลย
$currentUserUsername = '';
if (isset($_SESSION['userLogin'])) {
    $currentUserUsername = strtolower(trim($_SESSION['userLogin']));
} else if (isset($_SESSION['username'])) {
    $currentUserUsername = strtolower(trim($_SESSION['username']));
} else if (isset($_SESSION['logged_in_username'])) {
    $currentUserUsername = strtolower(trim($_SESSION['logged_in_username']));
} else if (!empty($_SERVER['AUTH_USER'])) {
    $parts = explode('\\', $_SERVER['AUTH_USER']);
    $currentUserUsername = strtolower(end($parts));
} else {
    if (isset($_GET['action'])) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'Session expired. Please login again.']);
        exit;
    }
    // ถ้ายังไม่ได้ Login ให้เด้งไปหน้า SSO Login
    // ** เปลี่ยน URL ตรงนี้ให้เด้งไปหน้า SSO Login ของระบบคุณ **
    header("Location: login.php");
    exit;
}

// ==========================================
// โหลดค่าการตั้งค่าฐานข้อมูลและรายชื่อพนักงานจาก config.php
// ==========================================
require_once __DIR__ . '/config.php';

    $helpdeskEmployees = [];
    try {
        if (in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $connHelpdesk = new PDO("mysql:host=$helpdeskServer;dbname=$helpdeskDB;charset=utf8mb4", $helpdeskUser, $helpdeskPass);
            $connHelpdesk->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } elseif (extension_loaded('mysqli')) {
            $connHelpdesk = new mysqli($helpdeskServer, $helpdeskUser, $helpdeskPass, $helpdeskDB);
            if (!$connHelpdesk->set_charset('utf8mb4')) {
                throw new RuntimeException('Unable to set Helpdesk connection charset');
            }
        } else {
            throw new RuntimeException('No MySQL driver is available for Helpdesk');
        }
        
        // ดึงข้อมูลจากตาราง user (สมมติชื่อคอลัมน์ username และมีการระบุชื่อจริง/นามสกุล)
        // ** หากคอลัมน์ใน DB ชื่อต่างจากนี้ โปรดแก้ไขให้ตรง (เช่น fname, lname, first_name) **
        $stmtHelpdesk = $connHelpdesk->query("SELECT id, internet_user AS username, mname AS name FROM user");
        
        if ($stmtHelpdesk) {
            $helpdeskEmployees = $connHelpdesk instanceof mysqli
                ? $stmtHelpdesk->fetch_all(MYSQLI_ASSOC)
                : $stmtHelpdesk->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch(Throwable $e) {
        $connHelpdesk = null;
        error_log('Helpdesk connection failed: ' . $e->getMessage());
    }

    $loggedInUserId = 0;
    $loggedInUserName = $currentUserUsername;
    foreach ($employees as $emp) {
        if (strtolower($emp['username']) === $currentUserUsername) {
            $loggedInUserId = (int)$emp['id'];
            $loggedInUserName = $emp['name'];
            break;
        }
    }
    if ($loggedInUserId === 0) {
        foreach ($helpdeskEmployees as $hdEmp) {
            if (strtolower($hdEmp['username'] ?? '') === $currentUserUsername) {
                $loggedInUserName = $hdEmp['name'];
                break;
            }
        }
    }


$tasks = [];

try {
    // เริ่มการเชื่อมต่อ (รองรับ UTF-8 ภาษาไทย)
    $conn = new PDO("sqlsrv:server=$serverName;Database=$database", $username, $password, array(
        PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8
    ));
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // ==========================================
    // API Endpoints
    // ==========================================
    if (isset($_GET['action'])) {
        header('Content-Type: application/json; charset=utf-8');
        
        function saveBase64File($base64String, $uploadDir = 'uploads/') {
            if (empty($base64String)) return null;
            if (strpos($base64String, 'data:') !== 0) return $base64String; // Already a URL/path
            
            if (preg_match('/^data:(.*?);base64,(.*)$/', $base64String, $matches)) {
                $mimeType = $matches[1];
                $base64Data = $matches[2];
            } else {
                return null;
            }
            
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            
            $extensions = [
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
                'application/pdf' => 'pdf', 'application/msword' => 'doc',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/vnd.ms-excel' => 'xls',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
                'application/vnd.ms-powerpoint' => 'ppt',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
                'text/csv' => 'csv', 'text/plain' => 'txt', 'application/zip' => 'zip',
                'application/x-rar-compressed' => 'rar',
                'application/octet-stream' => 'bin'
            ];
            $ext = isset($extensions[$mimeType]) ? $extensions[$mimeType] : 'file';
            $filename = uniqid('file_') . '_' . time() . '.' . $ext;
            $filePath = $uploadDir . $filename;
            
            if (file_put_contents($filePath, base64_decode($base64Data))) {
                return $filePath;
            }
            return null;
        }

        if ($_GET['action'] == 'create_task' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            
            try {
                $savedFilePath = saveBase64File($input['image'] ?? '');
                
                $sql = "INSERT INTO workload_overview_tasks 
                        (username, title, description, type, category, status, assigned_by, start_date, due_date, end_date, duration, received_date, image_path, routine_config, main_eval_topic, sub_eval_topic, development_type)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                
                $formatDate = function($dateStr) {
                    if (empty($dateStr)) return null;
                    if (strlen($dateStr) == 10) return $dateStr . 'T00:00:00';
                    return $dateStr . (strlen($dateStr) == 16 ? ':00' : '');
                };
                
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    $input['username'] ?? '',
                    $input['title'] ?? '',
                    $input['description'] ?? '',
                    $input['type'] ?? 'manual',
                    $input['category'] ?? 'support',
                    $input['status'] ?? 'สิ่งที่รอดำเนินการ',
                    $input['assigned_by'] ?? '',
                    $formatDate($input['start_date']),
                    $formatDate($input['due_date']),
                    $formatDate($input['end_date']),
                    $input['duration'] ?? null,
                    $input['received_date'] ?: null,
                    $savedFilePath,
                    $input['routine_config'] ?? null,
                    $input['main_eval_topic'] ?? '',
                    $input['sub_eval_topic'] ?? '',
                    $input['development_type'] ?? null
                ]);
                
                echo json_encode(['status' => 'success', 'message' => 'บันทึกข้อมูลเรียบร้อยแล้ว']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit;
        }
        
        
        
        if ($_GET['action'] == 'delete_comment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            try {
                // To be safe, verify the user owns the comment before deleting
                $sql = "DELETE FROM workload_overview_comments WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    $input['comment_id']
                ]);
                echo json_encode(['status' => 'success', 'id' => $conn->lastInsertId()]);
                exit;
            } catch (Exception $e) {
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
                exit;
            }
        }

        if ($_GET['action'] == 'add_comment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            try {
                $savedFilePath = saveBase64File($input['image'] ?? '');
                if (!empty($input['image']) && !$savedFilePath) {
                    throw new Exception('ไม่สามารถบันทึกไฟล์แนบได้');
                }
                try {
                    $conn->exec("IF COL_LENGTH('workload_overview_comments', 'username') IS NULL ALTER TABLE workload_overview_comments ADD username NVARCHAR(100) NULL");
                } catch (Exception $e) {}
                $sql = "INSERT INTO workload_overview_comments (task_id, user_id, username, comment_text, image_path) VALUES (?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    $input['task_id'],
                    $loggedInUserId,
                    $currentUserUsername,
                    $input['text'] ?? '',
                    $savedFilePath
                ]);
                echo json_encode(['status' => 'success', 'id' => (int)$conn->lastInsertId(), 'image' => $savedFilePath ?? '', 'timestamp' => date('Y-m-d\TH:i')]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit;
        }

if ($_GET['action'] == 'update_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            try {
                $formatDate = function($dateStr) {
                    if (empty($dateStr)) return null;
                    if (strlen($dateStr) == 10) return $dateStr . 'T00:00:00';
                    return $dateStr . (strlen($dateStr) == 16 ? ':00' : '');
                };
                
                $sql = "UPDATE workload_overview_tasks SET status = ?, end_date = ?, duration = ? WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    $input['status'],
                    $formatDate($input['end_date']),
                    $input['duration'] ?: null,
                    $input['id']
                ]);
                echo json_encode(['status' => 'success', 'id' => $conn->lastInsertId()]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit;
        }

        if ($_GET['action'] == 'delete_task' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            try {
                $sql = "DELETE FROM workload_overview_tasks WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$input['id']]);
                echo json_encode(['status' => 'success', 'id' => $conn->lastInsertId()]);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit;
        }

        if ($_GET['action'] == 'edit_task' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            try {
                $formatDate = function($dateStr) {
                    if (empty($dateStr)) return null;
                    if (strlen($dateStr) == 10) return $dateStr . 'T00:00:00';
                    return $dateStr . (strlen($dateStr) == 16 ? ':00' : '');
                };
                
                $sql = "UPDATE workload_overview_tasks 
                        SET username = ?, title = ?, description = ?, category = ?, status = ?, assigned_by = ?, 
                            start_date = ?, due_date = ?, end_date = ?, duration = ?, routine_config = ?, main_eval_topic = ?, sub_eval_topic = ?, development_type = ? ";
                
                $params = [
                    $input['username'] ?? '',
                    $input['title'] ?? '',
                    $input['description'] ?? '',
                    $input['category'] ?? 'support',
                    $input['status'] ?? 'สิ่งที่รอดำเนินการ',
                    $input['assigned_by'] ?? '',
                    $formatDate($input['start_date']),
                    $formatDate($input['due_date']),
                    $formatDate($input['end_date']),
                    $input['duration'] ?? null,
                    $input['routine_config'] ?? null,
                    $input['main_eval_topic'] ?? '',
                    $input['sub_eval_topic'] ?? '',
                    $input['development_type'] ?? null
                ];

                if (!empty($input['image'])) {
                    $savedFilePath = saveBase64File($input['image']);
                    if ($savedFilePath) {
                        $sql .= ", image_path = ? ";
                        $params[] = $savedFilePath;
                    }
                }

                $sql .= " WHERE id = ?";
                $params[] = $input['id'];

                $stmt = $conn->prepare($sql);
                $stmt->execute($params);
                
                echo json_encode(['status' => 'success', 'message' => 'แก้ไขข้อมูลเรียบร้อยแล้ว']);
            } catch (Exception $e) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit;
        }
    }

    // 1. ข้อมูลพนักงาน ($employees) โหลดมาจาก config.php แล้ว



    // 2. ดึงข้อมูลภาระงานจากตาราง workload_overview_tasks
    $sql_tasks = "SELECT * FROM workload_overview_tasks";
    $stmt_tasks = $conn->query($sql_tasks);
    if($stmt_tasks) {
        
        // Create comments table if not exists
        try {
            $conn->exec("
                IF NOT EXISTS (SELECT * FROM sysobjects WHERE name='workload_overview_comments' and xtype='U')
                CREATE TABLE workload_overview_comments (
                    id INT IDENTITY(1,1) PRIMARY KEY,
                    task_id INT NOT NULL,
                    user_id INT NOT NULL,
                    comment_text NVARCHAR(MAX),
                    image_path NVARCHAR(MAX),
                    created_at DATETIME DEFAULT GETDATE()
                )
            ");
        } catch(Exception $e) {}

        // Fetch all comments
        $all_comments = [];
        try {
            $conn->exec("IF COL_LENGTH('workload_overview_comments', 'username') IS NULL ALTER TABLE workload_overview_comments ADD username NVARCHAR(100) NULL");
        } catch(Exception $e) {}
        try {
            $hdIdToUsername = [];
            foreach ($helpdeskEmployees as $hdEmp) {
                if (!empty($hdEmp['id']) && !empty($hdEmp['username'])) {
                    $hdIdToUsername[(int)$hdEmp['id']] = strtolower(trim($hdEmp['username']));
                }
            }
            $usernameToEmp = [];
            foreach ($employees as $emp) {
                $usernameToEmp[strtolower(trim($emp['username']))] = $emp;
            }

            $stmt_comments = $conn->query("SELECT * FROM workload_overview_comments ORDER BY created_at ASC");
            if ($stmt_comments) {
                foreach($stmt_comments->fetchAll(PDO::FETCH_ASSOC) as $crow) {
                    $resolvedUserId = (int)$crow['user_id'];
                    $resolvedUsername = !empty($crow['username']) ? strtolower(trim($crow['username'])) : '';
                    $resolvedUserName = '';

                    if ($resolvedUsername === '' && isset($hdIdToUsername[$resolvedUserId])) {
                        $resolvedUsername = $hdIdToUsername[$resolvedUserId];
                        if (isset($usernameToEmp[$resolvedUsername])) {
                            $resolvedUserId = (int)$usernameToEmp[$resolvedUsername]['id'];
                            try {
                                $fixStmt = $conn->prepare("UPDATE workload_overview_comments SET user_id = ?, username = ? WHERE id = ?");
                                $fixStmt->execute([$resolvedUserId, $resolvedUsername, (int)$crow['id']]);
                            } catch (Exception $e) {}
                        }
                    } elseif ($resolvedUsername !== '' && isset($usernameToEmp[$resolvedUsername])) {
                        $resolvedUserId = (int)$usernameToEmp[$resolvedUsername]['id'];
                    }

                    if ($resolvedUsername !== '' && isset($usernameToEmp[$resolvedUsername])) {
                        $resolvedUserName = $usernameToEmp[$resolvedUsername]['name'];
                    }

                    $all_comments[$crow['task_id']][] = [
                        'id' => (int)$crow['id'],
                        'user_id' => $resolvedUserId,
                        'user_name' => $resolvedUserName,
                        'text' => $crow['comment_text'],
                        'image' => $crow['image_path'],
                        'timestamp' => str_replace(' ', 'T', substr($crow['created_at'], 0, 16))
                    ];
                }
            }
        } catch(Exception $e) {}
        
        $tasks_raw = $stmt_tasks->fetchAll(PDO::FETCH_ASSOC);

        foreach($tasks_raw as $row) {
            $user_id = 1; // Default fallback
            foreach ($employees as $emp) {
                if (!empty($emp['username']) && trim($emp['username']) === trim($row['username'])) {
                    $user_id = $emp['id'];
                    break;
                }
            }

            // ดึง comment แยกตรงนี้ หรือดึงมาจาก API ทีหลัง
            $tasks[] = [
                'id' => (int)$row['id'],
                'user_id' => $user_id,
                'username' => $row['username'],
        'user_ids' => array_map(function($u) use ($employees) {
            $u = trim($u);
            foreach ($employees as $emp) {
                if ($emp['username'] === $u) return (int)$emp['id'];
            }
            return null;
        }, explode(',', $row['username'])),
        'user_ids' => array_map(function($u) use ($employees) {
            $u = trim($u);
            foreach ($employees as $emp) {
                if ($emp['username'] === $u) return (int)$emp['id'];
            }
            return null;
        }, explode(',', $row['username'])),
        'user_ids' => array_map(function($u) use ($employees) {
            $u = trim($u);
            foreach ($employees as $emp) {
                if ($emp['username'] === $u) return (int)$emp['id'];
            }
            return null;
        }, explode(',', $row['username'])), 
                'title' => $row['title'],
                'start_date' => $row['start_date'] ? date('Y-m-d\TH:i', strtotime($row['start_date'])) : '',
                'end_date' => $row['end_date'] ? date('Y-m-d\TH:i', strtotime($row['end_date'])) : '',
                'due_date' => $row['due_date'] ? date('Y-m-d\TH:i', strtotime($row['due_date'])) : '',
                'duration' => $row['duration'],
                'routine_config' => $row['routine_config'],
                'status' => $row['status'],
                'assigned_by' => $row['assigned_by'],
                'received_date' => $row['received_date'] ? date('Y-m-d', strtotime($row['received_date'])) : '',
                'type' => $row['type'],
                'category' => $row['category'] ?? 'support', // หมวดหมู่ประเภทงาน (dev, support, network, งานช่าง)
                'main_eval_topic' => $row['main_eval_topic'] ?? '',
                'sub_eval_topic' => $row['sub_eval_topic'] ?? '',
                'development_type' => $row['development_type'] ?? '',
                'description' => $row['description'],
                'image' => $row['image_path'] ?? '',
                'priority' => $row['priority'],
                'comments' => isset($all_comments[(int)$row['id']]) ? $all_comments[(int)$row['id']] : [] 
            ];
        }
    }

    // ==========================================
    // FETCH HELPDESK TASKS
    // ==========================================
    try {
        if ($connHelpdesk instanceof PDO || $connHelpdesk instanceof mysqli) {
            $sql_hd = "SELECT * FROM case_work WHERE case_type = 'it' AND case_status != 'cancel' AND case_date_create >= '2025-10-01'";
            $stmt_hd = $connHelpdesk->query($sql_hd);
            $hd_raw = $connHelpdesk instanceof mysqli
                ? $stmt_hd->fetch_all(MYSQLI_ASSOC)
                : $stmt_hd->fetchAll(PDO::FETCH_ASSOC);
            
            $stmt_users = $connHelpdesk->query("SELECT id, internet_user FROM user");
            $hd_users = [];
            $helpdeskUsers = $connHelpdesk instanceof mysqli
                ? $stmt_users->fetch_all(MYSQLI_ASSOC)
                : $stmt_users->fetchAll(PDO::FETCH_ASSOC);
            foreach($helpdeskUsers as $u) {
                $hd_users[$u['id']] = $u['internet_user'];
            }
            
            foreach($hd_raw as $row) {
                $status = 'รอดำเนินการ'; // default
                $case_status = strtolower($row['case_status'] ?? '');
                if ($case_status === 'success') {
                    $status = 'เสร็จแล้ว';
                } else if ($case_status === 'accept_send' || strpos($case_status, 'accept') !== false || strpos($case_status, 'do') !== false) {
                    $status = 'กำลังดำเนินการ';
                }
                
                $admin_ids = explode('|', $row['case_admin_do'] ?? '');
                $assigned_usernames = [];
                foreach($admin_ids as $aid) {
                    $aid = trim($aid);
                    if(isset($hd_users[$aid])) {
                        $un = $hd_users[$aid];
                        // find in our $employees array
                        foreach($employees as $emp) {
                            if($emp['username'] === $un) {
                                $assigned_usernames[] = $un;
                                break;
                            }
                        }
                    }
                }
                
                // Duration calc
                $duration = '';
                if ($status === 'เสร็จแล้ว' && !empty($row['case_date_end']) && !empty($row['case_date_create'])) {
                    $start = new DateTime($row['case_date_create']);
                    $end = new DateTime($row['case_date_end']);
                    $diff = $start->diff($end);
                    
                    $days = $diff->days;
                    $hours = $diff->h;
                    $minutes = $diff->i;
                    
                    $durationParts = [];
                    if ($days > 0) $durationParts[] = $days . ' วัน';
                    if ($hours > 0) $durationParts[] = $hours . ' ชั่วโมง';
                    if ($minutes > 0) $durationParts[] = $minutes . ' นาที';
                    if (empty($durationParts)) $durationParts[] = '0 นาที';
                    
                    $duration = implode(' ', $durationParts);
                }
                
                $tasks[] = [
                    'id' => -1 * (int)$row['case_id'], // Negative ID to avoid conflict and signify helpdesk
                    'user_id' => 1,
                    'username' => implode(',', $assigned_usernames),
                    'user_ids' => array_map(function($u) use ($employees) {
                        $u = trim($u);
                        foreach ($employees as $emp) {
                            if ($emp['username'] === $u) return (int)$emp['id'];
                        }
                        return null;
                    }, $assigned_usernames),
                    'title' => $row['case_subject'] ?? 'No Subject',
                    'start_date' => !empty($row['case_date_create']) ? date('Y-m-d\TH:i', strtotime($row['case_date_create'])) : '',
                    'end_date' => !empty($row['case_date_end']) ? date('Y-m-d\TH:i', strtotime($row['case_date_end'])) : '',
                    'due_date' => '', // No due date
                    'status' => $status,
                    'duration' => $duration,
                    'description' => $row['case_detail_text'] ?? '',
                    // Do not expose Helpdesk attachments in Workload Overview.
                    // The source file remains untouched in the Helpdesk system.
                    'image' => '',
                    'type' => 'helpdesk',
                    'priority' => 0,
                    'assigned_by' => 'Helpdesk System',
                    'received_date' => !empty($row['case_date_create']) ? date('Y-m-d', strtotime($row['case_date_create'])) : '',
                    'category' => 'support',
                    'routine_config' => '',
                    'main_eval_topic' => '',
                    'sub_eval_topic' => '',
                    'development_type' => '',
                    'comments' => $all_comments[-1 * (int)$row['case_id']] ?? []
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('Helpdesk task query failed: ' . $e->getMessage());
    }

} catch (PDOException $e) {
    // กรณีที่ยังเชื่อมต่อ Database ไม่ได้ ให้ $tasks เป็น array ว่าง
    $tasks = [];
    // $employees = ... // ปล่อยให้ใช้ข้อมูลชั่วคราวด้านบนไปก่อน
    // เพื่อกันไม่ให้หน้าจอขาวเมื่อรันครั้งแรกที่ยังไม่ได้ใส่รหัสผ่านจริง
    // echo "Connection failed: " . $e->getMessage(); 
}


?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HelpDesk MEDNU - Dashboard</title>
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- FontAwesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <!-- Vis Timeline -->
    <script type="text/javascript" src="https://unpkg.com/vis-timeline@latest/standalone/umd/vis-timeline-graph2d.min.js"></script>
    <link href="https://unpkg.com/vis-timeline@latest/styles/vis-timeline-graph2d.min.css" rel="stylesheet" type="text/css" />
    <!-- SheetJS (Excel Export) -->
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>

    <style>
        :root {
            --primary-bg: #f4f7fe;
            --sidebar-bg: #8050e0;
            --sidebar-bg-gradient: linear-gradient(180deg, #8b5cf6 0%, #6d28d9 100%);
            --card-bg: #ffffff;
            --text-main: #2b3674;
            --text-secondary: #a3aed1;
            --color-completed: #00d2d3;
            --color-incomplete: #f94144;
            --shadow-sm: 0px 4px 10px rgba(0, 0, 0, 0.03);
            --shadow-md: 0px 10px 20px rgba(0, 0, 0, 0.05);
            --border-radius: 16px;
            --primary-btn: #4318FF;}
        * {margin: 0;padding: 0;box-sizing: border-box;font-family: 'Prompt', sans-serif;  }
        body {background-color: var(--primary-bg);color: var(--text-main);display: flex;min-height: 100vh;}
        /* Sidebar */
        .sidebar {width: 80px;background: var(--sidebar-bg-gradient);display: flex;flex-direction: column;align-items: center;padding-top: 20px;box-shadow: 4px 0 10px rgba(0,0,0,0.1);position: fixed;height: 100vh;z-index: 100;}
        .sidebar-logo {width: 50px;height: 50px;background-color: white;border-radius: 50%;display: flex;align-items: center;justify-content: center;margin-bottom: 40px;box-shadow: 0 4px 8px rgba(0,0,0,0.2);font-weight: bold;color: var(--sidebar-bg);font-size: 10px;text-align: center;line-height: 1.1;}
        .sidebar-menu {display: flex;flex-direction: column;gap: 20px;width: 100%; align-items: center; }
        .menu-item {width: 48px;height: 48px;border-radius: 12px;display: flex;align-items: center;justify-content: center;color: rgba(255,255,255,0.6);text-decoration: none;transition: all 0.3s ease;font-size: 20px;cursor: pointer;}
        .menu-item:hover, .menu-item.active {background-color: rgba(255,255,255,0.2);color: white;}
        /* Main Content */
        .main-content {flex: 1;margin-left: 80px;padding: 0;display: flex;flex-direction: column;}
        /* Topbar */
        .topbar {height: 70px;background-color: var(--card-bg);display: flex;align-items: center;justify-content: space-between;padding: 0 30px;box-shadow: var(--shadow-sm);z-index: 90;}
        .topbar-left {display: flex;align-items: center;gap: 40px; }
        .topbar-brand {font-size: 20px;font-weight: 700;color: var(--text-main); }
        .topbar-nav {display: flex;gap: 25px; }
        .nav-link {color: var(--text-secondary);text-decoration: none;font-weight: 500;font-size: 15px;transition: color 0.3s; }
        .nav-link:hover, .nav-link.active {color: var(--sidebar-bg);}
        .topbar-right {display: flex;align-items: center;gap: 15px;}
        .user-profile {display: flex;align-items: center;gap: 10px;text-align: right;  }
        .user-name {font-weight: 600;font-size: 14px;}
        .user-role {font-size: 12px;color: var(--text-secondary); }
        .user-avatar {width: 40px;height: 40px;background-color: #e2e8f0;border-radius: 50%;display: flex;align-items: center;justify-content: center;color: var(--text-secondary);}
        /* Dashboard Container */
        .dashboard-container {padding: 30px;max-width: 100%;margin: 0 auto;width: 100%;}
        /* Cards */
        .card {background: var(--card-bg);border-radius: var(--border-radius); padding: 24px; box-shadow: var(--shadow-md); margin-bottom: 24px;}
        /* Header Card */
        .header-card { display: flex;justify-content: space-between; align-items: center; }
        .header-title h2 {font-size: 18px; font-weight: 700;color: var(--text-main);margin-bottom: 4px; }
        .header-title p { font-size: 14px; color: var(--text-secondary);}
        .header-actions {display: flex; align-items: center; gap: 15px;}
        .date-range { background-color: var(--primary-bg);padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px;color: var(--text-main); display: flex; align-items: center;}
        /* Buttons */
        .btn-primary { background-color: var(--primary-btn);color: white;border: none; padding: 10px 20px; border-radius: 8px;font-weight: 600; font-size: 14px; cursor: pointer; transition: all 0.3s; display: flex;align-items: center;gap: 8px; box-shadow: 0 4px 6px rgba(67, 24, 255, 0.2); } 
        .btn-primary:hover { background-color: #3311cc;transform: translateY(-1px); box-shadow: 0 6px 12px rgba(67, 24, 255, 0.3); }
        .btn-secondary { background-color: #e2e8f0; color: #475569;  border: none; padding: 10px 20px;border-radius: 8px; font-weight: 600;font-size: 14px;cursor: pointer; transition: all 0.2s; }
        .btn-secondary:hover {background-color: #cbd5e1; }
        .btn-clear { background-color: transparent; color: var(--text-secondary);border: 1px solid #d1d5db; padding: 8px 12px; border-radius: 8px;font-weight: 500; font-size: 13px; cursor: pointer; transition: all 0.2s; }
        .btn-clear:hover {background-color: #f1f5f9;color: #ef4444; }
        /* Chart Section (Removed) */
        
        /* Kanban Board Styles */
        .kanban-board { display: flex; gap: 12px; overflow-x: auto; padding-bottom: 20px; align-items: flex-start;}
        .kanban-column { flex: 1; min-width: 210px; background: #f4f5f7; border-radius: 12px; padding: 12px; display: flex; flex-direction: column; gap: 12px; border-top: 12px solid #cbd5e1; box-shadow: 0 2px 4px rgba(0,0,0,0.02);}
        .kanban-cards { display: flex; flex-direction: column; gap: 12px; overflow-y: auto; max-height: 65vh; padding-right: 4px; }
        .kanban-cards::-webkit-scrollbar { width: 6px; }
        .kanban-cards::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        .kanban-column[data-status="สิ่งที่รอดำเนินการ"] { border-top-color: #64748b; }
        .kanban-column[data-status="กำลังดำเนินการ"] { border-top-color: #3b82f6; }
        .kanban-column[data-status="งาน MA"] { border-top-color: #8b5cf6; }
        .kanban-column[data-status="เสร็จแล้ว"] { border-top-color: #10b981; }
        .kanban-column[data-status="งานตก timeline"] { border-top-color: #ef4444; }
        .kanban-column[data-status="งานพัฒนาแล้วไม่ได้ใช้จริง"] { border-top-color: #f59e0b; }
        
        .kanban-col-header { font-weight: 700; color: #334155; font-size: 14px; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center; }
        .kanban-badge { background: #e2e8f0; padding: 2px 8px; border-radius: 12px; font-size: 12px; color: #475569; }
        
        .kanban-card { background: white; border-radius: 8px; padding: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); cursor: pointer; transition: all 0.2s; border: 1px solid #e2e8f0; }
        .kanban-card:hover { transform: translateY(-3px); box-shadow: 0 6px 12px rgba(0,0,0,0.1); border-color: #cbd5e1; }
        .kanban-card-title { font-weight: 600; font-size: 13px; color: var(--text-main); margin-bottom: 8px; line-height: 1.4; }
        .kanban-card-meta { display: flex; justify-content: space-between; align-items: center; font-size: 11px; color: var(--text-secondary); margin-top: 10px; padding-top: 10px; border-top: 1px dashed #e2e8f0; }
        .kanban-avatar { width: 24px; height: 24px; border-radius: 50%; background: var(--sidebar-bg); color: white; display: flex; align-items: center; justify-content: center; font-size: 10px; font-weight: bold; }

        /* Task Details Section */
        #taskDetailsSection {display: block; animation: fadeIn 0.5s ease;}
        .details-header-wrapper {display: flex;justify-content: space-between; align-items: flex-start;margin-bottom: 20px;flex-wrap: wrap;gap: 15px;}
        .filter-group {display: flex; gap: 12px; background-color: var(--primary-bg);  padding: 10px 15px;border-radius: 12px;align-items: center; }

        /* Custom Multi-select Dropdown */
        .custom-multi-select { position: relative; width: 100%; font-size: 14px; }
        .select-box { display: flex; justify-content: space-between; align-items: center; border: 1px solid #cbd5e1; padding: 10px 12px; border-radius: 8px; background: white; cursor: pointer; color: var(--text-main); transition: border-color 0.2s; }
        .select-box:hover { border-color: #94a3b8; }
        .select-options { position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #cbd5e1; border-radius: 8px; max-height: 200px; overflow-y: auto; z-index: 100; box-shadow: 0 4px 12px rgba(0,0,0,0.1); margin-top: 4px; padding: 8px; display: none; }
        .select-option-label { display: flex; align-items: center; gap: 8px; padding: 8px; cursor: pointer; border-radius: 4px; color: var(--text-main); }
        .select-option-label:hover { background: #f1f5f9; }
        .select-option-label input[type="checkbox"] { accent-color: var(--sidebar-bg); width: 16px; height: 16px; cursor: pointer; }
        .form-select, .form-input { padding: 8px 12px;border-radius: 8px;border: 1px solid #d1d5db; outline: none; font-size: 14px; color: var(--text-main);background-color: white;font-family: 'Prompt', sans-serif; width: 100%;}
        .form-input[type="month"] { width: 160px;}
        .form-select:focus, .form-input:focus { border-color: var(--sidebar-bg);box-shadow: 0 0 0 2px rgba(128, 80, 224, 0.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); }}
        .task-month-group { margin-bottom: 20px;}
        .task-month-title {font-size: 16px; font-weight: 700;color: var(--sidebar-bg); margin-bottom: 15px;padding-bottom: 10px;border-bottom: 2px solid var(--primary-bg);display: flex; align-items: center; gap: 10px;}
        /* Modern Table for Tasks */
        .task-table-container {overflow-x: auto;}
        .task-table { width: 100%;border-collapse: separate;border-spacing: 0 8px;min-width: 1000px; /* ขยายให้กว้างขึ้นเพื่อป้องกันเนื้อหาบีบอัด */table-layout: fixed; /* ใช้ fixed layout เพื่อบังคับไม่ให้ cell เลื่อนหรือหดตาม content แบบสะเปะสะปะ */}
        .task-table th { text-align: left; padding: 12px 16px; color: var(--text-secondary);font-size: 13px;font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
        .task-table tbody tr { background-color: var(--primary-bg);transition: all 0.2s ease;cursor: pointer;}
        .task-table tbody tr:hover { transform: translateY(-2px);box-shadow: 0 4px 8px rgba(0,0,0,0.05);}
        .task-table td { padding: 16px; font-size: 14px; color: var(--text-main);vertical-align: top; /* จัดให้อยู่ด้านบน */ word-break: break-word; /* ป้องกันคำยาวทะลุ */ }
        .task-table td:first-child { border-top-left-radius: 12px;border-bottom-left-radius: 12px;font-weight: 600; }
        .task-table td:last-child {border-top-right-radius: 12px;border-bottom-right-radius: 12px; }
        .date-cell { /* display: flex บน td จะทำให้โครงสร้าง table พัง */ padding-top: 16px; vertical-align: top;}
        .date-time {font-size: 12px; color: var(--text-secondary);margin-top: 4px; }
        /* Status Badges */
        .status-badge {padding: 6px 12px; border-radius: 20px; font-size: 12px;font-weight: 600;display: inline-flex;align-items: center; gap: 6px; white-space: nowrap; }
        .status-completed { background-color: rgba(0, 210, 211, 0.1);color: #00a8a8;}
        .status-incomplete { background-color: rgba(249, 65, 68, 0.1); color: #d13032;}
        .source-badge {font-size: 11px;padding: 4px 8px; border-radius: 6px; margin-left: 8px; font-weight: normal;white-space: nowrap;display: inline-block; /* ป้องกันไม่ให้โดนตัดในบรรทัดเล็กๆ */}
        .source-helpdesk { background-color: #ffeaa7; color: #d35400; }
        .source-manual { background-color: #dfe6e9; color: #2d3436; }
        .empty-state {text-align: center; padding: 40px;color: var(--text-secondary); }
        .empty-state i {font-size: 48px; margin-bottom: 16px;color: #cbd5e1; }
                /* Vis Timeline Customization */
        .vis-item { font-size: 12px; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); border: none; padding: 2px 6px; }
        
        .tl-todo { background-color: #64748b !important; color: white !important; border-color: #475569 !important; }
        .tl-doing { background-color: #3b82f6 !important; color: white !important; border-color: #2563eb !important; }
        .tl-ma { background-color: #8b5cf6 !important; color: white !important; border-color: #7c3aed !important; }
        .tl-done { background-color: #10b981 !important; color: white !important; border-color: #059669 !important; }
        .tl-overdue { background-color: #ef4444 !important; color: white !important; border-color: #dc2626 !important; }
        .tl-pending { background-color: #f59e0b !important; color: white !important; border-color: #d97706 !important; }
        
        .vis-item { font-weight: 500; font-size: 13px; }

        .vis-item .vis-item-content { padding: 0 4px; }

        /* Modal Styles */
        .modal-overlay {position: fixed; top: 0; left: 0; right: 0; bottom: 0; background-color: rgba(0,0,0,0.5);display: flex;align-items: center; justify-content: center;z-index: 1000; opacity: 0;
            visibility: hidden; transition: all 0.3s; backdrop-filter: blur(4px); }
        .modal-overlay.active {opacity: 1; visibility: visible; }
        .modal-container { background-color: white; border-radius: 1ฆ0px; width: 100%;max-width: 900px;box-shadow: 0 20px 40px rgba(0,0,0,0.2); transform: translateY(20px); transition: all 0.3s;     overflow: hidden; }
        .modal-overlay.active .modal-container { transform: translateY(0); }
        .modal-header {padding: 20px 24px; border-bottom: 1px solid #f1f5f9;display: flex;justify-content: space-between; align-items: center;}
        .modal-header h3 {font-size: 18px;font-weight: 700;color: var(--text-main); }
        .close-modal {background: none;border: none; font-size: 20px;color: var(--text-secondary);cursor: pointer; transition: color 0.2s;}
        .close-modal:hover { color: #ef4444;}
        .modal-body {padding: 24px;  max-height: calc(100vh - 200px); overflow-y: auto; }
        .form-group { margin-bottom: 16px;}
        .form-group label {display: block; margin-bottom: 6px;font-size: 14px; font-weight: 600; color: var(--text-main); }
        .form-row { display: flex; gap: 16px;}
        .form-col { flex: 1; }
        .modal-footer { padding: 16px 24px;border-top: 1px solid #f1f5f9; background-color: #f8fafc; display: flex; justify-content: flex-end; gap: 12px; }
        .login-user-tag {display: inline-flex; align-items: center; gap: 8px; background-color: #f1f5f9; padding: 8px 12px; border-radius: 8px; font-size: 14px; color: var(--text-main); font-weight: 500;}

    </style>
</head>
<body>
    
    

    <!-- Main Content -->
    
    <!-- Sidebar -->
    <div class="sidebar">
        <div class="sidebar-logo">
            Workload<br>Overview
        </div>
        <div class="sidebar-menu">
            <a href="javascript:location.reload();" class="menu-item active"><i class="fa-solid fa-house"></i></a>
        </div>
    </div>
    <div class="main-content">
        
        <!-- Topbar -->
        <div class="topbar">
            <div class="topbar-left">
                <div class="topbar-brand">Workload Overview</div>
                <div class="topbar-nav">
     
                </div>
            </div>
            <div class="topbar-right" style="display:flex; align-items:center;">
                <!-- Bell Icon -->
                <div style="position: relative; margin-right: 20px; display: flex; align-items: center; cursor: pointer;" onclick="showNotifications()" title="การแจ้งเตือน">
                    <i class="fa-solid fa-bell" style="font-size: 20px; color: var(--text-secondary);"></i>
                    <span id="bellBadge" style="display: none; position: absolute; top: -5px; right: -5px; background: #ef4444; color: white; border-radius: 50%; font-size: 10px; width: 16px; height: 16px; align-items: center; justify-content: center; font-weight: bold;">0</span>
                </div>
                
                <div class="user-profile">
                    <div>
                        <div class="user-name"> <?= $loggedInUserName ?> </div>
                    </div>
                    <div class="user-avatar">
                        <i class="fa-solid fa-user"></i>
                    </div>
                </div>
                <button style="border:none; background:none; color:var(--text-secondary); font-size:20px; cursor:pointer; margin-left:10px;" title="Logout" onclick="window.location.href='index.php?action=logout'">
                    <i class="fa-solid fa-right-from-bracket"></i>
                </button>
            </div>
        </div>
    <div class="dashboard-container">
            <!-- Header Card -->
            <!-- Header Card -->
            <div class="card header-card" style="display: flex; flex-direction: column; gap: 16px; align-items: stretch;">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <div class="header-title">
                        <h2>งานบริหารเทคโนโลยีสารสนเทศและนวัตกรรม</h2>
                    </div>
                    <div class="header-actions">
                        <div style="display: flex; gap: 10px; align-items: center;">
                            <button class="btn-secondary" onclick="openCalendarModal()" style="padding: 10px 16px; background: #fff; color: #0078d4; border: 1px solid #0078d4;">
                                <i class="fa-regular fa-calendar-days" style="margin-right: 6px;"></i> ปฏิทินทีม
                            </button>
                            <button class="btn-secondary" onclick="openTimelineModal()" style="padding: 10px 16px; background: #fff; color: #2b3674; border: 1px solid #2b3674;">
                                <i class="fa-solid fa-list-check" style="margin-right: 6px;"></i> ปฏิทิน Timeline
                            </button>
                            <button class="btn-secondary" onclick="openKPIModal()" style="padding: 10px 16px; background: #fff; color: var(--sidebar-bg); border: 1px solid var(--sidebar-bg);" disabled="disabled">
                                <i class="fa-solid fa-chart-line" style="margin-right: 6px;"></i> รายงาน
                            </button>
                            <button class="btn-secondary" onclick="exportToCSV()" style="padding: 10px 16px; background: #fff; color: #235c2d; border: 1px solid #235c2d;" >
                                <i class="fa-solid fa-file-excel" style="color: #166534; margin-right: 6px;"></i> ส่งออก Excel
                            </button>
                            <button class="btn-primary" onclick="openAddTaskModal()">
                                <i class="fa-solid fa-plus"></i> เพิ่มภาระงาน
                            </button>
                        </div>
                    </div>
                </div>
                
                <!-- Filter Group and Stats at Top -->
                <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px dashed #cbd5e1; padding-top: 16px;">
                    <div class="filter-group" style="background: transparent; padding: 0; display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <i class="fa-solid fa-filter" style="color: var(--sidebar-bg);"></i>
                            <span style="font-size: 14px; font-weight: 500; color: var(--text-main);">กรองข้อมูล:</span>
                        </div>
                        <input type="text" id="searchTask" class="form-input" placeholder="ค้นหาชื่องาน/รหัส..." onkeyup="renderKanbanBoard()" style="width: 150px;">
                        <select id="filterCategory" class="form-select" onchange="renderKanbanBoard()" style="width: 250px;">
                            <option value="all">Core Process (กระบวนการหลัก)</option>
                            <option value="dev">Dev</option>
                            <option value="support">Support</option>
                            <option value="network">Network</option>
                            <option value="งานช่าง">งานช่าง</option>
                            <option value="จัดซื้อจัดจ้าง">จัดซื้อจัดจ้าง</option>
                        </select>
                        <select id="filterEmployee" class="form-select" onchange="handleEmployeeChange()" style="width: 150px;">
                            <option value="all">-พนักงานทุกคน-</option>
                            <?php foreach($employees as $emp): ?>
                                <option value="<?= $emp['id'] ?>"><?= $emp['name'] ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="month" id="filterMonthYear" class="form-input" onchange="renderKanbanBoard()">
                        <select id="filterMainEval" class="form-select" onchange="updateFilterSubEvalTopics(); renderKanbanBoard()" style="width: 250px;">
                            <option value="all">-- ทุกหัวข้อหลัก --</option>
                            <option value="1. การพัฒนาระบบสารสนเทศ">1. การพัฒนาระบบสารสนเทศ</option>
                            <option value="2. การให้บริการและปรึกษาด้านไอที">2. การให้บริการและปรึกษาด้านไอที</option>
                            <option value="3. การจัดการฐานข้อมูลแฟ้มมาตรฐานการเรียกเก็บลูกหนี้ค่ารักษาพยาบาล">3. การจัดการฐานข้อมูลแฟ้มมาตรฐานการเรียกเก็บลูกหนี้ค่ารักษาพยาบาล</option>
                            <option value="4. การจัดการความมั่นคงปลอดภัยเทคโนโลยีสารสนเทศ">4. การจัดการความมั่นคงปลอดภัยเทคโนโลยีสารสนเทศ</option>
                            <option value="5. การดูแลและบำรุงรักษาระบบโครงสร้างพื้นฐานด้านเทคโนโลยีสารสนเทศ">5. การดูแลและบำรุงรักษาระบบโครงสร้างพื้นฐานด้านเทคโนโลยีสารสนเทศ</option>
                            <option value="6. การจัดซื้อจัดจ้างและบริหารสัญญาด้านเทคโนโลยีสารสนเทศ">6. การจัดซื้อจัดจ้างและบริหารสัญญาด้านเทคโนโลยีสารสนเทศ</option>
                        </select>
                        <select id="filterSubEval" class="form-select" onchange="renderKanbanBoard()" style="width: 250px;">
                            <option value="all">-- ทุกหัวข้อย่อย --</option>
                        </select>
                        <select id="filterType" class="form-select" onchange="renderKanbanBoard()" style="width: 150px;">
                            <option value="all">งานทั้งหมด</option>
                            <option value="manual">เพิ่มเอง</option>
                            <option value="helpdesk">Helpdesk</option>
                        </select>
                        <button class="btn-clear" onclick="clearFilter()"><i class="fa-solid fa-xmark" style="margin-right:4px;"></i>ล้างค่า</button>
                        <button class="btn-clear" id="btnToggleNegative" onclick="toggleNegativeColumn()" style="border-color: #f59e0b; color: #d97706; background-color: #fffbeb;">
                            <i class="fa-solid fa-eye" style="margin-right:4px;"></i>งานที่ไม่ได้ใช้จริง
                        </button>
                    </div>

                    <!-- Stats Cards Section (Right Aligned) -->
                    <div id="dashboardStatsContainer" style="display: flex; gap: 12px;">
                        <!-- Filled by JS -->
                    </div>
                </div>
            </div>



            <!-- Task Kanban Board Card -->
            <div class="card" id="taskDetailsSection" style="padding-bottom: 10px;">
                <div class="details-header-wrapper" style="margin-bottom: 16px;">
                    <div class="chart-header" style="margin-bottom: 0;">
                        <h3 id="detailsHeaderName">กระดานภาระงาน</h3>
                        <p style="margin-bottom: 0;">รายการงานที่ได้รับมอบหมายทั้งหมด</p>
                    </div>
                </div>
                
                <div id="taskDetailsContent">
                    <!-- Dynamic content will be loaded here -->
                </div>
            </div>

        </div>
    </div>

    <!-- Modal เพิ่มงาน -->
    <div class="modal-overlay" id="addTaskModal">
        <div class="modal-container">
            <div class="modal-header">
                <h3 id="addTaskModalTitle"><i class="fa-solid fa-list-check" style="color: var(--sidebar-bg); margin-right: 8px;"></i>บันทึกภาระงานใหม่</h3>
                <button class="close-modal" onclick="closeAddTaskModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            
            <form id="addTaskForm" onsubmit="handleAddTaskSubmit(event)">
                <input type="hidden" id="editTaskId" value="">
                <input type="hidden" id="editTaskGroupIds" value="">
                <div class="modal-body">
                    <div class="form-group">
                        <label>พนักงานผู้รับผิดชอบ <span style="color: red;">*</span></label>
                        <div class="custom-multi-select">
                            <div class="select-box" onclick="toggleMultiSelect()">
                                <span id="selectedCount">เลือกพนักงาน...</span>
                                <i class="fa-solid fa-chevron-down"></i>
                            </div>
                            <div class="select-options" id="assigneeOptions">
                                <!-- Injected by JS -->
                            </div>
                        </div>
                    </div>
                    
                    <div class="form-row" style="display: grid; grid-template-columns: 2fr 1fr; gap: 16px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="taskTitle">ชื่องาน <span style="color: red;">*</span></label>
                            <input type="text" id="taskTitle" class="form-input" list="completedTasksList" required placeholder="เช่น ซ่อมคอมพิวเตอร์">
                            <datalist id="completedTasksList">
                                <!-- Injected by JS -->
                            </datalist>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="taskPhase">Phase / แก้ครั้งที่</label>
                            <input type="text" id="taskPhase" class="form-input" placeholder="เช่น 2, แก้รอบแรก">
                        </div>
                    </div>
                    
                    <div class="form-group">
                        <label for="taskDes">รายละเอียดเพิ่มเติม</label>
                        <textarea id="taskDes" class="form-input" rows="3" placeholder="ระบุรายละเอียดของงานนี้..."></textarea>
                    </div>

                    <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="taskStart">วันที่เริ่มต้น <span style="color: red;">*</span></label>
                            <input type="date" id="taskStart" class="form-input" required>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="taskDue">กำหนดส่ง (ถ้ามี)</label>
                            <input type="date" id="taskDue" class="form-input">
                        </div>
                    </div>

                    <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px; margin-bottom: 20px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>ผู้มอบหมายงาน / รับงานจาก</label>
                            <select id="taskAssigner" class="form-select" required>
                                <option value="-">-- ไม่ระบุ --</option>
                                <option value="ธนากร พงษ์ปลื้ม">ธนากร พงษ์ปลื้ม</option>
                                <option value="ธนพล แก้วคำปา">ธนพล แก้วคำปา</option>
                                <option value="รินทร์ณภัทร โตคำ">รินทร์ณภัทร โตคำ</option>
                            </select>
                            <!--<input type="text" id="taskAssigner" class="form-input" placeholder="เช่น แผนกบุคคล..." required>-->
                        </div>
                                                  <div class="form-group" style="margin-bottom: 0;">
                              <label>ระบบงาน (Development Type) <span id="devTypeRequiredStar" style="color: red;">*</span></label>
                              <select id="taskDevelopmentType" class="form-select" onchange="toggleExportDataDropdown()">
                                  <option value="-">-- ไม่ระบุ --</option>
                                  <option value="ระบบพัฒนาใหม่">ระบบพัฒนาใหม่</option>
                                  <option value="ปรับปรุงเพิ่มเติมจากระบบเดิม">ปรับปรุงเพิ่มเติมจากระบบเดิม</option>
                                  <option value="รายงานพัฒนาใหม่">รายงานพัฒนาใหม่</option>
                                  <option value="รายงานเพิ่มเติมจากเดิม">รายงานเพิ่มเติมจากเดิม</option>
                                  <option value="ดึงข้อมูลสารสนเทศ">ดึงข้อมูลสารสนเทศ(Export Data)</option>
                                  <option value="อื่นๆ">อื่นๆ</option>
                              </select>
                          </div>
                          <div class="form-group" id="taskExportDataContainer" style="margin-bottom: 0; display: none;">
                              <label>ประเภทข้อมูลสารสนเทศ (Export Data) <span style="color: red;">*</span></label>
                              <select id="taskExportDataType" class="form-select">
                                  <option value="">-- เลือกประเภทข้อมูล --</option>
                                  <option value="โรค">โรค</option>
                                  <option value="หัตถการ">หัตถการ</option>
                                  <option value="Lab">Lab</option>
                                  <option value="X-ray">X-ray</option>
                                  <option value="ยา">ยา</option>
                                  <option value="การเงิน">การเงิน</option>
                                  <option value="รับบริการ">รับบริการ</option>
                                  <option value="ส่งเบิก">ส่งเบิก</option>
                                  <option value="วิจัย">วิจัย</option>
                                  <option value="เวชภัณฑ์">เวชภัณฑ์</option>
                                  <option value="ระบบคลัง">ระบบคลัง</option>
                                  <option value="ตัวชี้วัด">ตัวชี้วัด</option>
                                  <option value="อื่นๆ">อื่นๆ</option>
                              </select>
                          </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>ประเภทงาน</label>
                            <select id="taskCategory" class="form-select" onchange="toggleDevTypeRequired()">
                                <option value="dev">Dev</option>
                                <option value="support">Support</option>
                                <option value="network">Network</option>
                                <option value="งานช่าง">งานช่าง</option>
                                <option value="จัดซื้อจัดจ้าง">จัดซื้อจัดจ้าง</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>สถานะงาน</label>
                            <select id="taskStatus" class="form-select" onchange="toggleTaskEnd()">
                                <option value="สิ่งที่รอดำเนินการ">สิ่งที่รอดำเนินการ</option>
                                <option value="กำลังดำเนินการ">กำลังดำเนินการ</option>
                                <option value="งาน MA">งาน MA</option>
                                <option value="เสร็จแล้ว">เสร็จแล้ว</option>
                                <option value="งานตก timeline">งานตก timeline</option>
                                <option value="งานพัฒนาแล้วไม่ได้ใช้จริง">งานพัฒนาแล้วไม่ได้ใช้จริง</option>
                            </select>
                        </div>
                    </div>
                    
                    
                          <div class="form-group" id="taskRoutineContainer" style="display: none; margin-top: 16px;">
                              <label>รอบการทำงาน (งาน MA)</label>
                              <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px;" id="routineOptions">
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุกวัน"> ทำทุกวัน</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="จันทร์"> จันทร์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="อังคาร"> อังคาร</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="พุธ"> พุธ</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="พฤหัสบดี"> พฤหัสบดี</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ศุกร์"> ศุกร์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="เสาร์"> เสาร์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="อาทิตย์"> อาทิตย์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุกสัปดาห์"> ทำทุกสัปดาห์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทุก 2 สัปดาห์"> ทุก 2 สัปดาห์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทุก 3 สัปดาห์"> ทุก 3 สัปดาห์</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุกเดือน"> ทำทุกเดือน</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุก 2 เดือน"> ทำทุก 2 เดือน</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุก 3 เดือน"> ทำทุก 3 เดือน</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุก 6 เดือน"> ทำทุก 6 เดือน</label>
                                  <label style="display: flex; align-items: center; gap: 4px; font-weight: normal; cursor: pointer;"><input type="checkbox" value="ทำทุกปี"> ทำทุกปี</label>
                              </div>
                          </div>
    
                          <div class="form-group" id="taskEndContainer" style="display: none; background: #f8fafc; padding: 12px; border-radius: 8px; border: 1px dashed #cbd5e1; margin-bottom: 20px;">
                        <label for="taskEnd" style="color: var(--sidebar-bg); font-weight: 600;">ระบุเวลาที่ทำงานนี้เสร็จสิ้น <span style="color: red;">*</span> <span style="font-size: 12px; font-weight: normal; color: var(--text-secondary);">(เนื่องจากเลือกสถานะ "เสร็จแล้ว")</span></label>
                        <input type="date" id="taskEnd" class="form-input">
                    </div>
                    
                    <div class="form-row">
                        <div class="form-col">
                            <div class="form-group">
                                <label>หัวข้อการประเมินหลัก</label>
                                <select id="mainEvalTopic" class="form-select" onchange="updateSubEvalTopics()">
                                    <option value="">-- เลือกหัวข้อการประเมินหลัก --</option>
                                    <option value="1. การพัฒนาระบบสารสนเทศ">1. การพัฒนาระบบสารสนเทศ</option>
                                    <option value="2. การให้บริการและปรึกษาด้านไอที">2. การให้บริการและปรึกษาด้านไอที</option>
                                    <option value="3. การจัดการฐานข้อมูลแฟ้มมาตรฐานการเรียกเก็บลูกหนี้ค่ารักษาพยาบาล">3. การจัดการฐานข้อมูลแฟ้มมาตรฐานการเรียกเก็บลูกหนี้ค่ารักษาพยาบาล</option>
                                    <option value="4. การจัดการความมั่นคงปลอดภัยเทคโนโลยีสารสนเทศ">4. การจัดการความมั่นคงปลอดภัยเทคโนโลยีสารสนเทศ</option>
                                    <option value="5. การดูแลและบำรุงรักษาระบบโครงสร้างพื้นฐานด้านเทคโนโลยีสารสนเทศ">5. การดูแลและบำรุงรักษาระบบโครงสร้างพื้นฐานด้านเทคโนโลยีสารสนเทศ</option>
                                    <option value="6. การจัดซื้อจัดจ้างและบริหารสัญญาด้านเทคโนโลยีสารสนเทศ">6. การจัดซื้อจัดจ้างและบริหารสัญญาด้านเทคโนโลยีสารสนเทศ</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-col">
                            <div class="form-group">
                                <label>หัวข้อการประเมิน (ย่อย)</label>
                                <select id="subEvalTopic" class="form-select">
                                    <option value="">-- เลือกหัวข้อการประเมินย่อย --</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="taskImage">แนบไฟล์ (เช่น PNG, JPEG, JPG, pdf, doc , docx, xls , xlsx, csv, ppt, pptx, txt)</label>
                        <input type="file" id="taskImage" class="form-input" style="padding: 6px;" accept=".png,.jpeg,.jpg,.pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.txt">
                    </div>
                </div>
                
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeAddTaskModal()">ยกเลิก</button>
                    <button type="submit" class="btn-primary" id="addTaskSubmitBtn">
                        <i class="fa-regular"></i> <span id="addTaskSubmitBtnText">บันทึกข้อมูล</span>
                    </button>
                </div>
            </form>
        </div>
    </div>



    <!-- Modal แสดงรายละเอียดงาน -->
    <div class="modal-overlay" id="viewTaskModal">
        <div class="modal-container" style="max-width: 500px;">
            <div class="modal-header">
                <h3><i class="fa-solid fa-circle-info" style="color: var(--sidebar-bg); margin-right: 8px;"></i>รายละเอียดภาระงาน</h3>
                <button class="close-modal" onclick="closeViewTaskModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body" id="viewTaskBody">
                <!-- ข้อมูลจะถูกใส่ผ่าน JS -->
            </div>
            <div class="modal-footer" style="display: flex; justify-content: space-between;">
                <div id="viewTaskFooterLeft"></div>
                <button type="button" class="btn-secondary" onclick="closeViewTaskModal()">ปิดหน้าต่าง</button>
            </div>
        </div>
    </div>

    <!-- Modal Google Calendar -->
    <div class="modal-overlay" id="calendarModal">
        <div class="modal-container" style="max-width: 98vw; height: 95vh; display: flex; flex-direction: column;">
            <div class="modal-header">
                <h3><i class="fa-brands fa-microsoft" style="color: #0078d4; margin-right: 8px;"></i>ปฏิทินกิจกรรมทีม (Outlook Calendar)</h3>
                <button class="close-modal" onclick="closeCalendarModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body" style="padding: 0; flex: 1; overflow: hidden; position: relative;">
                <iframe src="https://outlook.office365.com/owa/calendar/8088ef4e34dd49b4911f06ad9e30eb93@nu.ac.th/e9cb7bcd4720496d9207c78fb704a3861746485467614349415/calendar.html" style="border: 0" width="100%" height="100%" frameborder="0" scrolling="no"></iframe>
            </div>
            <div class="modal-footer" style="padding: 12px 24px; display: flex; justify-content: space-between; align-items: center;">
                <div style="font-size: 13px; color: var(--text-secondary);">* สามารถตั้งค่าเปลี่ยนลิงก์ (Embed URL) เป็นปฏิทินของทีมได้ในโค้ดระบบ</div>
                <button type="button" class="btn-secondary" onclick="closeCalendarModal()">ปิดหน้าต่าง</button>
            </div>
        </div>
    </div>

    <!-- Modal Team Timeline -->
    <div class="modal-overlay" id="timelineModal">
        <div class="modal-container" style="max-width: 98vw; height: 95vh; display: flex; flex-direction: column;">
            <div class="modal-header">
                <h3><i class="fa-solid fa-timeline" style="color: var(--sidebar-bg); margin-right: 8px;"></i>Timeline งานของทีม</h3>
                <button class="close-modal" onclick="closeTimelineModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body" style="padding: 16px; flex: 1; overflow: hidden; display: flex; flex-direction: column;">
                <div style="margin-bottom: 16px; display: flex; gap: 24px; align-items: center;">
                    <div style="display: flex; gap: 12px; align-items: center;">
                        <label style="font-weight: 600; font-size: 14px;">ช่วงเวลา:</label>
                        <select class="form-select" style="width: 150px; padding: 6px;" onchange="updateTimelineWindow(this.value)">
                            <option value="today">วันนี้</option>
                            <option value="week">สัปดาห์นี้</option>
                            <option value="month" selected>เดือนนี้</option>
                            <option value="year">ปีนี้</option>
                        </select>
                    </div>
                    <div style="display: flex; gap: 12px; align-items: center;">
                        <label style="font-weight: 600; font-size: 14px;">ผู้รับผิดชอบ:</label>
                        <select id="timelineEmployeeFilter" class="form-select" style="width: 250px; padding: 6px;" onchange="renderTimeline()">
                            <option value="all">ภาพรวม</option>
                            <option value="overview">ทุกคน</option>
                            <!-- Options populated by JS -->
                        </select>
                    </div>
                </div>
                <div id="timelineVisualization" style="flex: 1; min-height: 0; display: block; border: 1px solid #e2e8f0; border-radius: 8px;"></div>
            </div>
            <div class="modal-footer" style="padding: 12px 24px; display: flex; justify-content: space-between; align-items: center;">
                <div style="font-size: 13px; color: var(--text-secondary);">* ดึงข้อมูลระยะเวลาของงานแต่ละคนมาแสดงผลอัตโนมัติ เลื่อนซ้ายขวาเพื่อดู Timeline ได้</div>
                <button type="button" class="btn-secondary" onclick="closeTimelineModal()">ปิดหน้าต่าง</button>
            </div>
        </div>
    </div>

    <!-- Modal KPI Report -->
    <div class="modal-overlay" id="kpiModal">
        <div class="modal-container" style="max-width: 900px;">
            <div class="modal-header">
                <h3><i class="fa-solid fa-chart-line" style="color: var(--sidebar-bg); margin-right: 8px;"></i>รายงานประเมินภาระงานและ KPI พนักงาน</h3>
                <button class="close-modal" onclick="closeKPIModal()"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body" style="padding: 24px; background: #f8fafc;">
                <div id="kpiSummary" style="margin-bottom: 24px; padding: 16px; background: white; border-radius: 12px; border: 1px solid #e2e8f0; font-size: 14px; color: var(--text-main); line-height: 1.6;">
                    <!-- Summary generated by JS -->
                </div>
                
                <div style="margin-bottom: 24px; padding: 16px; background: white; border-radius: 12px; border: 1px solid #e2e8f0;">
                    <canvas id="kpiChart" height="200"></canvas>
                </div>

                <div class="task-table-container">
                    <table class="task-table" style="min-width: unset; width: 100%; background: white; border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0; border-collapse: collapse;">
                        <thead style="background: var(--primary-bg);">
                            <tr>
                                <th style="border-bottom: 2px solid #cbd5e1;">พนักงาน</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">รับงานทั้งหมด</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">เสร็จสิ้น</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">ตรงเวลา</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">ล่าช้า</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">คะแนนรวม</th>
                                <th style="text-align: center; border-bottom: 2px solid #cbd5e1;">ประเมิน</th>
                            </tr>
                        </thead>
                        <tbody id="kpiTableBody">
                            <!-- Rows generated by JS -->
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeKPIModal()">ปิดหน้าต่าง</button>
            </div>
        </div>
    </div>

    
    
    <script>
        // Data from PHP
        const employees = <?= json_encode($employees) ?>;
        // เก็บไว้ในตัวแปร let เพื่อให้แก้ไข (push) ได้ตอนหน้าบ้าน
        let allTasks = <?= json_encode($tasks) ?>;
        
        // ข้อมูลผู้ใช้ที่ Login (ID 1 = น.ส.ปาณิสรา)
        const loggedInUserId = <?= $loggedInUserId ?>;
        const loggedInUserName = '<?= $loggedInUserName ?>';
        
        let currentSelectedUserId = null;
        let currentSelectedUserName = "";
        let currentStatFilter = 'all';
        
        // Month translation helper
        const thaiMonths = [
            "มกราคม", "กุมภาพันธ์", "มีนาคม", "เมษายน", "พฤษภาคม", "มิถุนายน",
            "กรกฎาคม", "สิงหาคม", "กันยายน", "ตุลาคม", "พฤศจิกายน", "ธันวาคม"
        ];
        
        const thaiMonthsShort = [
            "ม.ค.", "ก.พ.", "มี.ค.", "เม.ย.", "พ.ค.", "มิ.ย.",
            "ก.ค.", "ส.ค.", "ก.ย.", "ต.ค.", "พ.ย.", "ธ.ค."
        ];
        
        let isNegativeColumnVisible = false;
        function toggleNegativeColumn() {
            isNegativeColumnVisible = !isNegativeColumnVisible;
            const btn = document.getElementById('btnToggleNegative');
            if (btn) {
                if (isNegativeColumnVisible) {
                    btn.innerHTML = '<i class="fa-solid fa-eye-slash" style="margin-right:4px;"></i>ซ่อนงานที่ไม่ได้ใช้จริง';
                    btn.style.backgroundColor = '#f1f5f9';
                    btn.style.borderColor = '#d1d5db';
                    btn.style.color = 'var(--text-secondary)';
                } else {
                    btn.innerHTML = '<i class="fa-solid fa-eye" style="margin-right:4px;"></i>งานที่ไม่ได้ใช้จริง';
                    btn.style.backgroundColor = '#fffbeb';
                    btn.style.borderColor = '#f59e0b';
                    btn.style.color = '#d97706';
                }
            }
            renderKanbanBoard();
        }

        // Format dates
        function formatThaiDate(dateString) {
            if (!dateString) return "-";
            const date = new Date(dateString);
            const d = date.getDate();
            const m = thaiMonths[date.getMonth()];
            const y = date.getFullYear() + 543;
            return `${d} ${m} ${y}`;
        }
        
        function formatThaiDateTime(dateString) {
            if (!dateString) return "-";
            const date = new Date(dateString);
            const d = date.getDate().toString().padStart(2, '0');
            const m = thaiMonthsShort[date.getMonth()];
            const y = (date.getFullYear() + 543).toString().slice(-2);
            
            const hr = date.getHours().toString().padStart(2, '0');
            const min = date.getMinutes().toString().padStart(2, '0');
            
            return `<div>${d} ${m} ${y}</div><div class="date-time"><i class="fa-regular fa-clock"></i> ${hr}:${min} น.</div>`;
        }

        // (Removed Chart.js initialization)
        
        // Load initial data (First User)
        
        let globalAlertTasks = [];
        function checkNotifications() {
            if (!loggedInUserId || loggedInUserId === 0) return; // Only show for logged in valid user
            
            const now = new Date();
            now.setHours(0,0,0,0);
            const threeDaysFromNow = new Date(now);
            threeDaysFromNow.setDate(now.getDate() + 3);
            
            let alertTasks = [];
            
            allTasks.forEach(t => {
                if (!isMyTask(t)) return;
                
                let sDate = t.start_date ? new Date(t.start_date) : null;
                let dDate = t.due_date ? new Date(t.due_date) : null;
                if (sDate) sDate.setHours(0,0,0,0);
                if (dDate) dDate.setHours(0,0,0,0);
                
                let reason = [];
                let statusStr = String(t.status).trim();
                
                const isPending = statusStr.includes('รอดำเนินการ');
                const isDoing = statusStr.includes('กำลังดำเนินการ');
                const isOverdue = statusStr.includes('ตก timeline');
                
                // 1. เลยกำหนดเริ่มงาน
                if (isPending && sDate && sDate < now) {
                    reason.push('<span style="color:#eab308; font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> เลยกำหนดเริ่มงาน</span>');
                }
                
                // 2. เลยกำหนดส่งงาน
                if ((isPending || isDoing || isOverdue) && dDate && dDate < now) {
                    reason.push('<span style="color:#ef4444; font-weight:600;"><i class="fa-solid fa-circle-exclamation"></i> เลยกำหนดส่งงาน</span>');
                }
                // 3. ใกล้ถึงกำหนดส่งงาน
                else if ((isPending || isDoing) && dDate && dDate >= now && dDate <= threeDaysFromNow) {
                    let diffTime = Math.abs(dDate - now);
                    let diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24));
                    let dayText = diffDays === 0 ? 'วันนี้' : 'อีก ' + diffDays + ' วัน';
                    reason.push(`<span style="color:#f97316; font-weight:600;"><i class="fa-solid fa-clock"></i> ถึงกำหนด (${dayText})</span>`);
                }
                
                if (reason.length > 0) {
                    alertTasks.push({ task: t, reasons: reason });
                }
            });
            
            globalAlertTasks = alertTasks;
            
            const bellBadge = document.getElementById('bellBadge');
            if (bellBadge) {
                if (alertTasks.length > 0) {
                    bellBadge.style.display = 'flex';
                    bellBadge.innerText = alertTasks.length;
                } else {
                    bellBadge.style.display = 'none';
                }
            }
        }

        function showNotifications() {
            if (globalAlertTasks.length === 0) {
                // If they click the bell when no notifications, maybe show a small toast or just alert
                alert("ไม่มีการแจ้งเตือนใหม่ในขณะนี้");
                return;
            }
            
            let html = '';
            globalAlertTasks.forEach(item => {
                html += `
                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid #3b82f6; border-radius: 8px; padding: 12px; margin-bottom: 12px;">
                        <div style="font-weight: 600; color: #1e293b; margin-bottom: 6px; cursor:pointer;" onclick="document.getElementById('notificationModal').classList.remove('active'); viewTaskDetails(${item.task.id});">${item.task.title}</div>
                        <div style="font-size: 13px; margin-bottom: 4px;">${item.reasons.join(' | ')}</div>
                        <div style="font-size: 12px; color: #64748b;">เริ่ม: ${item.task.start_date ? formatThaiDate(item.task.start_date) : '-'} | ส่ง: ${item.task.due_date ? formatThaiDate(item.task.due_date) : '-'}</div>
                    </div>
                `;
            });
            document.getElementById('notificationContent').innerHTML = html;
            document.getElementById('notificationModal').classList.add('active');
        }

        document.addEventListener('DOMContentLoaded', () => {
            currentSelectedUserId = 'all'; // Default to all employees
            renderKanbanBoard();
            setTimeout(checkNotifications, 500);
        });

        window.reopenTaskId = null;
        window.reopenNewStatus = null;

        function handleEmployeeChange() {
            const selectVal = document.getElementById('filterEmployee').value;
            currentSelectedUserId = selectVal === 'all' ? 'all' : parseInt(selectVal);
            renderKanbanBoard();
        }

        function setStatFilter(type) {
            currentStatFilter = type;
            renderKanbanBoard();
        }

        // Function: Clear Filter
        function clearFilter() {
            document.getElementById('filterEmployee').value = 'all';
            currentSelectedUserId = 'all';
            document.getElementById('filterMonthYear').value = '';
            document.getElementById('filterType').value = 'all';
            document.getElementById('searchTask').value = '';
            document.getElementById('filterCategory').value = 'all';
            if (document.getElementById('filterMainEval')) document.getElementById('filterMainEval').value = 'all';
            if (document.getElementById('filterSubEval')) {
                const subSel = document.getElementById('filterSubEval');
                subSel.innerHTML = '<option value=\"all\">-- ทุกหัวข้อย่อย --</option>';
                subSel.value = 'all';
            }
            currentStatFilter = 'all';
            renderKanbanBoard();
        }

        function renderKanbanBoard() {
            const content = document.getElementById('taskDetailsContent');
            const filterVal = document.getElementById('filterMonthYear').value;
            const filterTypeVal = document.getElementById('filterType').value;
            const searchVal = document.getElementById('searchTask').value.toLowerCase();

            let filteredTasks = allTasks;
            
            // กรองตามคำค้นหา (ค้นหาจากชื่องาน, รายละเอียด หรือ ID)
            if (searchVal) {
                filteredTasks = filteredTasks.filter(t => 
                    t.title.toLowerCase().includes(searchVal) || 
                    (t.description && t.description.toLowerCase().includes(searchVal)) ||
                    t.id.toString() === searchVal
                );
            }
            
            // กรองตามหมวดหมู่ประเภทงาน
            const categoryVal = document.getElementById('filterCategory').value;
            if (categoryVal && categoryVal !== 'all') {
                filteredTasks = filteredTasks.filter(t => t.category === categoryVal);
            }
            
            // กรองตามบุคคล
            if (currentSelectedUserId !== 'all') {
                filteredTasks = filteredTasks.filter(t => t.user_ids && t.user_ids.includes(currentSelectedUserId));
            }
            
            // กรองตามหัวข้อประเมินหลัก/ย่อย
            const mainEvalVal = document.getElementById('filterMainEval') ? document.getElementById('filterMainEval').value : 'all';
            const subEvalVal = document.getElementById('filterSubEval') ? document.getElementById('filterSubEval').value : 'all';
            if (mainEvalVal !== 'all') {
                filteredTasks = filteredTasks.filter(t => t.main_eval_topic === mainEvalVal);
            }
            if (subEvalVal !== 'all') {
                filteredTasks = filteredTasks.filter(t => t.sub_eval_topic === subEvalVal);
            }

            // กรองข้อมูลด้วย input type="month"
            if (filterVal) {
                const [fYear, fMonth] = filterVal.split('-');
                filteredTasks = filteredTasks.filter(task => {
                    const taskDate = new Date(task.received_date);
                    return taskDate.getFullYear() === parseInt(fYear) && (taskDate.getMonth() + 1) === parseInt(fMonth);
                });
            }

            renderStatsCards(filteredTasks);

            // Apply stat filter click
            if (currentStatFilter === 'completed') {
                filteredTasks = filteredTasks.filter(t => t.status === 'เสร็จแล้ว');
            } else if (currentStatFilter === 'overdue') {
                const now = new Date();
                now.setHours(0,0,0,0);
                filteredTasks = filteredTasks.filter(t => {
                    if (t.status === 'เสร็จแล้ว' || !t.due_date) return false;
                    const d = new Date(t.due_date);
                    d.setHours(0,0,0,0);
                    return d < now;
                });
            }

            // นับจำนวนและอัปเดตตัวเลขใน Dropdown ประเภทงาน
            const countAll = filteredTasks.length;
            const countManual = filteredTasks.filter(t => t.type === 'manual').length;
            const countHelpdesk = filteredTasks.filter(t => t.type === 'helpdesk').length;
            
            const filterTypeSelect = document.getElementById('filterType');
            filterTypeSelect.options[0].text = `งานทั้งหมด (${countAll})`;
            filterTypeSelect.options[1].text = `เพิ่มเอง (${countManual})`;
            filterTypeSelect.options[2].text = `Helpdesk (${countHelpdesk})`;

            // กรองประเภทงาน
            if (filterTypeVal !== 'all') {
                filteredTasks = filteredTasks.filter(t => t.type === filterTypeVal);
            }
            
            // จัดกลุ่มงานตามสถานะ
            const columns = {
                'สิ่งที่รอดำเนินการ': [],
                'กำลังดำเนินการ': [],
                'งานตก timeline': [],
                'งาน MA': [],
                'งานพัฒนาแล้วไม่ได้ใช้จริง': [],
                'เสร็จแล้ว': [],
            };
            
            // Group identical tasks by title, due_date and status
            filteredTasks.forEach(task => {
                let currentStatus = task.status;
                if (currentStatus !== 'เสร็จแล้ว' && currentStatus !== 'งานพัฒนาแล้วไม่ได้ใช้จริง' && task.due_date) {
                    const now = new Date();
                    now.setHours(0,0,0,0);
                    const dueDate = new Date(task.due_date);
                    dueDate.setHours(0,0,0,0);
                    if (dueDate < now) {
                        currentStatus = 'งานตก timeline';
                        task.status = 'งานตก timeline';
                    }
                }
                task.task_ids = [task.id]; // keep for UI compatibility
            });

            filteredTasks
                .sort((a, b) => new Date(a.start_date) - new Date(b.start_date))
                .forEach(task => {
                if (columns[task.status]) {
                    columns[task.status].push(task);
                } else {
                     columns['สิ่งที่รอดำเนินการ'].push(task);
                }
            });

            // สร้าง HTML สำหรับ Kanban Board
            let html = '<div class="kanban-board">';
            
            for (const [statusName, tasksInStatus] of Object.entries(columns)) {
                // Sort by start_date for all columns so we can group by month
                tasksInStatus.sort((a, b) => {
                    const dateA = a.start_date ? new Date(a.start_date) : new Date(0);
                    const dateB = b.start_date ? new Date(b.start_date) : new Date(0);
                    return dateA - dateB;
                });

                html += `
                    <div class="kanban-column" data-status="${statusName}" ${(statusName === 'งานพัฒนาแล้วไม่ได้ใช้จริง' && !isNegativeColumnVisible) || (statusName === 'งานตก timeline' && categoryVal === 'support') ? 'style="display: none;"' : ''}>
                        <div class="kanban-col-header">
                            <span>${statusName}</span>
                            <span class="kanban-badge">${tasksInStatus.length}</span>
                        </div>
                        <div class="kanban-cards">
                `;
                
                let currentMonthYear = '';
                tasksInStatus.forEach((t, index) => {
                    if (t.start_date) {
                        const startDate = new Date(t.start_date);
                        const monthYear = thaiMonths[startDate.getMonth()] + ' ' + (startDate.getFullYear() + 543);
                        if (monthYear !== currentMonthYear) {
                            currentMonthYear = monthYear;
                            html += `<div style="border-bottom: 1px solid #cbd5e1; margin: 16px 0 8px; text-align: center; color: #64748b; font-size: 11px; line-height: 0.1em; font-weight: 500;"><span style="background:#f4f5f7; padding:0 8px;">เดือน ${monthYear}</span></div>`;
                        }
                    }

                    const seqNum = index + 1;
                    const sourceClass = t.type === 'helpdesk' ? 'source-helpdesk' : 'source-manual';
                    const sourceText = t.type === 'helpdesk' ? 'Helpdesk' : 'เพิ่มเอง';
                    
                    // หาชื่อพนักงานทั้งหมด
                    const avatarsHtml = (t.user_ids || []).map(uid => {
                        const e = employees.find(em => String(em.id) === String(uid));
                        if (!e) return '';
                        const name = e.name;
                        const init = name.replace('น.ส.', '').replace('นาย', '').substring(0, 2);
                        return `<div class="kanban-avatar" title="${name}">${init}</div>`;
                    }).join('');
                    const empName = avatarsHtml ? '' : '?'; // fallback if needed

                    // Check Due Date
                    let dueHtml = '';
                    let cardStyle = '';
                    if (t.due_date && t.status !== 'เสร็จแล้ว') {
                        const now = new Date();
                        now.setHours(0,0,0,0);
                        const dueDate = new Date(t.due_date);
                        dueDate.setHours(0,0,0,0);
                        const diffHours = (dueDate - now) / 3600000;
                        
                        if (diffHours < 0) {
                            // Overdue
                            const thaiDueDate = formatThaiDate(t.due_date);
                            dueHtml = `<span style="font-size: 11px; font-weight: bold; color: #ef4444; background: #fee2e2; padding: 2px 6px; border-radius: 4px;"><i class="fa-solid fa-circle-exclamation"></i>  ${thaiDueDate}</span>`;
                        } else if (diffHours <= 24) {
                            // Nearing Due
                            dueHtml = `<span style="font-size: 11px; font-weight: bold; color: #f59e0b; background: #fef3c7; padding: 2px 6px; border-radius: 4px;"><i class="fa-solid fa-clock"></i> ใกล้ถึงกำหนด</span>`;
                        }
                    }

                    // Handle image thumbnail
                    let imageHtml = '';
                    if (t.image && t.image !== '') {
                        if (t.image.startsWith('data:image/') || t.image.match(/\.(jpeg|jpg|gif|png)$/i)) {
                            imageHtml = `<div style="margin-bottom: 8px; border-radius: 6px; overflow: hidden; height: 100px; background: #f1f5f9; display: flex; align-items: center; justify-content: center;">
                                            <img src="${t.image}" style="width: 100%; height: 100%; object-fit: cover;" onerror="this.parentElement.style.display='none'">
                                         </div>`;
                        } else {
                            imageHtml = `<div style="margin-bottom: 8px; padding: 6px 10px; border-radius: 6px; background: #f1f5f9; border: 1px dashed #cbd5e1; color: var(--text-secondary); font-size: 12px; display: flex; align-items: center; gap: 6px;">
                                            <i class="fa-solid fa-paperclip"></i> มีไฟล์แนบ
                                         </div>`;
                        }
                    }

                    let commentsHtml = '';
                    if (t.comments && t.comments.length > 0) {
                        commentsHtml = `<div style="color: var(--text-secondary);"><i class="fa-regular fa-comment"></i> ${t.comments.length}</div>`;
                    }

                    let startDateColor = 'var(--text-secondary)';
                    let startDateFontWeight = 'normal';
                    let startDateSuffix = '';
                    if (t.start_date && statusName === 'สิ่งที่รอดำเนินการ') {
                        const now = new Date();
                        now.setHours(0,0,0,0);
                        const sDate = new Date(t.start_date);
                        sDate.setHours(0,0,0,0);
                        if (sDate < now) {
                            startDateColor = '#ef4444';
                            startDateFontWeight = 'bold';
                            startDateSuffix = ' (เลยกำหนดวันเริ่มงาน)';
                        }
                    }

                    html += `
                        <div class="kanban-card" onclick="viewTaskDetails(${t.task_ids[0]}, [${t.user_ids.join(',')}], [${t.task_ids.join(',')}])" style="${cardStyle}">
                            ${imageHtml}
                            <div style="margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                                <div>
                                    <span class="source-badge ${sourceClass}" style="margin-left: 0;">${sourceText}</span>
                                    <span class="source-badge" style="background: #e0e7ff; color: #4338ca; margin-left: 4px;">${t.category ? t.category.toUpperCase() : 'SUPPORT'}</span>
                                          ${t.development_type && t.development_type !== '-' ? `<span class="source-badge" style="background: #d1fae5; color: #059669; margin-left: 4px;">${t.development_type}</span>` : ''}
                                </div>
                                ${dueHtml}
                            </div>
                            <div class="kanban-card-title">${statusName === 'สิ่งที่รอดำเนินการ' ? `<span style="color: var(--sidebar-bg); font-weight: 800; margin-right: 4px;">#${seqNum}</span> ` : ''}${t.title}</div>
                            ${t.description ? `<div style="font-size: 12px; color: var(--text-secondary); margin-bottom: 12px; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; line-height: 1.5;">${t.description}</div>` : ''}
                            <div style="font-size: 11px; color: ${startDateColor}; font-weight: ${startDateFontWeight}; margin-bottom: 8px;">
                                <i class="fa-regular fa-calendar" style="margin-right: 4px;"></i>${t.start_date ? formatThaiDate(t.start_date) : '-'}${startDateSuffix}
                            </div>
                            
                              ${t.routine_config && t.routine_config !== '[]' && t.routine_config !== 'null' ? `<div style="display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 8px;">
                                  ${(() => {
                                      try { 
                                          return JSON.parse(t.routine_config).map(r => `<span style="background: #e0e7ff; color: #4338ca; padding: 2px 6px; border-radius: 4px; font-size: 10px; font-weight: 600;">${r}</span>`).join(''); 
                                      } catch(e) { return ''; }
                                  })()}
                              </div>` : ''}
        
                              <div class="kanban-card-meta">
                                <div style="display: flex; gap: 12px; align-items: center;">
                                    ${commentsHtml}
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                                    ${avatarsHtml}
                                </div>
                            </div>
                        </div>
                    `;
                });
                
                html += `</div></div>`; // Close cards and column
            }
            
            html += '</div>'; // Close board
            
            content.innerHTML = html;
        }

        // --------------------------------------------------------
        // Modal Logic
        // --------------------------------------------------------
        function openAddTaskModal() {
            document.getElementById('editTaskId').value = '';
            document.getElementById('editTaskGroupIds').value = '';
            document.getElementById('mainEvalTopic').value = '';
            document.getElementById('subEvalTopic').innerHTML = '<option value="">-- เลือกหัวข้อการประเมินย่อย --</option>';
            document.getElementById('taskPhase').value = '';
            document.getElementById('addTaskModalTitle').innerHTML = '<i class="fa-solid fa-list-check" style="color: var(--sidebar-bg); margin-right: 8px;"></i>บันทึกภาระงานใหม่';
            document.getElementById('addTaskSubmitBtnText').textContent = 'บันทึกข้อมูล';
            
            // เซ็ตวันที่ปัจจุบันเป็นค่าเริ่มต้น
            const now = new Date();
            now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
            const nowStr = now.toISOString().slice(0,10);
            
            // Build employee custom multi-select options
            let checkboxHtml = '';
            employees.forEach(emp => {
                const isChecked = '';
                checkboxHtml += `
                    <label class="select-option-label">
                        <input type="checkbox" name="taskAssignees" value="${emp.id}" data-name="${emp.name}" ${isChecked} onchange="updateSelectedCount()">
                        ${emp.name}
                    </label>
                `;
            });
            document.getElementById('assigneeOptions').innerHTML = checkboxHtml;
            document.getElementById('assigneeOptions').style.display = 'none';
            updateSelectedCount();
            
            // Populate datalist with completed tasks
            const dataList = document.getElementById('completedTasksList');
            let dataListHtml = '';
            const completedTitles = [...new Set(allTasks.filter(t => t.status === 'เสร็จแล้ว').map(t => t.title))];
            completedTitles.forEach(title => {
                dataListHtml += `<option value="${title}">`;
            });
            dataList.innerHTML = dataListHtml;
            
            document.getElementById('taskStart').value = nowStr;
            
            document.getElementById('taskExportDataType').value = '';
            toggleTaskEnd();
            toggleDevTypeRequired();
            toggleExportDataDropdown();
            
            document.getElementById('addTaskModal').classList.add('active');
        }

        function editTask(taskId) {

            const task = allTasks.find(t => t.id == taskId);
            if (!checkTaskOwnership(task)) {
                alert('คุณไม่มีสิทธิ์แก้ไขหรือลบงานของผู้อื่น');
                renderKanbanBoard();
                return;
            }

            if (!task) return;
            
            closeViewTaskModal();
            openAddTaskModal();
            
            // Override title and button text
            document.getElementById('addTaskModalTitle').innerHTML = '<i class="fa-solid fa-pen" style="color: var(--sidebar-bg); margin-right: 8px;"></i>แก้ไขภาระงาน';
            document.getElementById('addTaskSubmitBtnText').textContent = 'บันทึกการแก้ไข';
            
            // Populate fields
            document.getElementById('editTaskId').value = task.id;
            document.getElementById('editTaskGroupIds').value = task.task_ids ? task.task_ids.join(',') : task.id;
            
            // Handle Title and Phase
            let title = task.title;
            let phase = '';
            const phaseMatch = title.match(/\(Phase: (.*?)\)$/);
            if (phaseMatch) {
                phase = phaseMatch[1];
                title = title.replace(/\s*\(Phase: .*?\)$/, '');
            }
            document.getElementById('taskTitle').value = title;
            document.getElementById('taskPhase').value = phase;
            
            document.getElementById('taskDes').value = task.description || '';
            document.getElementById('taskStart').value = (task.start_date || '').slice(0, 10);
            document.getElementById('taskDue').value = (task.due_date || '').slice(0, 10);
            document.getElementById('taskEnd').value = (task.end_date || '').slice(0, 10);
            
            // Handle taskAssigner properly if it's a select but data is not in options
            const assignerSelect = document.getElementById('taskAssigner');
            let foundAssigner = false;
            for (let i = 0; i < assignerSelect.options.length; i++) {
                if (assignerSelect.options[i].value === task.assigned_by) {
                    foundAssigner = true;
                    break;
                }
            }
            if (!foundAssigner && task.assigned_by) {
                const newOption = document.createElement('option');
                newOption.value = task.assigned_by;
                newOption.textContent = task.assigned_by;
                assignerSelect.appendChild(newOption);
            }
            assignerSelect.value = task.assigned_by || '';
            document.getElementById('taskCategory').value = task.category || 'support';
            const rawDevType = task.development_type || '-';
            const exportMatch = rawDevType.match(/^ดึงข้อมูลสารสนเทศ\s*\((.*)\)$/);
            if (exportMatch) {
                document.getElementById('taskDevelopmentType').value = 'ดึงข้อมูลสารสนเทศ';
                document.getElementById('taskExportDataType').value = exportMatch[1];
            } else {
                document.getElementById('taskDevelopmentType').value = rawDevType;
                document.getElementById('taskExportDataType').value = '';
            }
            document.getElementById('mainEvalTopic').value = task.main_eval_topic || '';
            updateSubEvalTopics(task.sub_eval_topic || '');
            document.getElementById('taskStatus').value = task.status || 'สิ่งที่รอดำเนินการ';
            
            // Check correct users
            const checkboxes = document.querySelectorAll('input[name="taskAssignees"]');
            checkboxes.forEach(cb => {
                cb.checked = (task.user_ids || [task.user_id]).includes(parseInt(cb.value));
            });
            updateSelectedCount();
            
            toggleTaskEnd();
            toggleDevTypeRequired();
            toggleExportDataDropdown();
            if (task.status === 'เสร็จแล้ว' && task.end_date) {
                document.getElementById('taskEnd').value = task.end_date.slice(0, 10);
            }
        }

        function toggleDevTypeRequired() {
            const category = document.getElementById('taskCategory').value;
            const star = document.getElementById('devTypeRequiredStar');
            if (star) {
                star.style.display = (category === 'dev') ? 'inline' : 'none';
            }
        }

        function toggleExportDataDropdown() {
            const devType = document.getElementById('taskDevelopmentType').value;
            const container = document.getElementById('taskExportDataContainer');
            const select = document.getElementById('taskExportDataType');
            if (container && select) {
                if (devType === 'ดึงข้อมูลสารสนเทศ') {
                    container.style.display = 'block';
                } else {
                    container.style.display = 'none';
                    select.value = '';
                }
            }
        }

        function toggleTaskEnd() {
            const status = document.getElementById('taskStatus').value;
            const endContainer = document.getElementById('taskEndContainer');
            const endInput = document.getElementById('taskEnd');
            
            const routineContainer = document.getElementById('taskRoutineContainer');
              if (routineContainer) {
                  routineContainer.style.display = (status === 'งาน MA') ? 'block' : 'none';
              }
              
              if (status === 'เสร็จแล้ว') {
                endContainer.style.display = 'block';
                endInput.required = true;
                if (!endInput.value) {
                    const now = new Date();
                    now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                    endInput.value = now.toISOString().slice(0,10);
                }
            } else {
                endContainer.style.display = 'none';
                endInput.required = false;
            }
        }

        function closeAddTaskModal() {
            document.getElementById('addTaskModal').classList.remove('active');
            document.getElementById('addTaskForm').reset();
            document.getElementById('editTaskId').value = '';
            document.getElementById('editTaskGroupIds').value = '';
            document.getElementById('mainEvalTopic').value = '';
            document.getElementById('subEvalTopic').innerHTML = '<option value="">-- เลือกหัวข้อการประเมินย่อย --</option>';
        }

        function calculateDuration(startStr, endStr) {
            const start = new Date(startStr);
            const end = new Date(endStr);
            
            if (end < start) return "เวลาไม่ถูกต้อง";
            
            const diffMs = end - start;
            const diffMins = Math.floor(diffMs / 60000);
            const hours = Math.floor(diffMins / 60);
            const mins = diffMins % 60;
            
            if (hours > 24) return Math.floor(hours/24) + " วัน";
            if (hours > 0 && mins > 0) return `${hours} ชม. ${mins} นาที`;
            if (hours > 0) return `${hours} ชั่วโมง`;
            return `${mins} นาที`;
        }

        function sanitizeText(str) {
            if (!str) return '';
            // ลบอักขระพิเศษที่ WAF ของมหาลัยมักจะบล็อก
            return str.replace(/[<>"'%\\|{}\[\]]/g, '');
        }

        function handleAddTaskSubmit(e) {
            e.preventDefault();
            
            let title = sanitizeText(document.getElementById('taskTitle').value);
            const phase = sanitizeText(document.getElementById('taskPhase').value.trim());
            if (phase) {
                title = `${title} (Phase: ${phase})`;
            }
            
            const description = sanitizeText(document.getElementById('taskDes').value);
            const start = document.getElementById('taskStart').value;
            const due = document.getElementById('taskDue').value;
            const assigner = document.getElementById('taskAssigner').value;
            const category = document.getElementById('taskCategory').value;
            let devType = document.getElementById('taskDevelopmentType').value;
            const exportDataType = document.getElementById('taskExportDataType').value;
            const status = document.getElementById('taskStatus').value;
            const imageInput = document.getElementById('taskImage');

            if (category === 'dev' && (!devType || devType === '-')) {
                alert('กรุณาเลือกระบบงาน (Development Type) สำหรับงานประเภท Dev');
                document.getElementById('taskDevelopmentType').focus();
                return;
            }

            if (devType === 'ดึงข้อมูลสารสนเทศ') {
                if (!exportDataType) {
                    alert('กรุณาเลือกประเภทข้อมูลสารสนเทศ (Export Data)');
                    document.getElementById('taskExportDataType').focus();
                    return;
                }
                devType = `ดึงข้อมูลสารสนเทศ (${exportDataType})`;
            }

              const routineConfig = [];
              if (status === 'งาน MA') {
                  document.querySelectorAll('#routineOptions input:checked').forEach(cb => routineConfig.push(cb.value));
              }
        
            
            // Get selected assignees
            const selectedAssignees = [];
            document.querySelectorAll('input[name="taskAssignees"]:checked').forEach(cb => {
                selectedAssignees.push(parseInt(cb.value));
            });
            
            if (selectedAssignees.length === 0) {
                alert('กรุณาเลือกพนักงานผู้รับผิดชอบอย่างน้อย 1 คน');
                return;
            }
            
            // กำหนดเวลาสิ้นสุดและระยะเวลาหากสถานะเป็นเสร็จแล้ว
            let end = '';
            let durationText = '-';
            const routineContainer = document.getElementById('taskRoutineContainer');
              if (routineContainer) {
                  routineContainer.style.display = (status === 'งาน MA') ? 'block' : 'none';
              }
              
              if (status === 'เสร็จแล้ว') {
                end = document.getElementById('taskEnd').value;
                if (!end) {
                    const now = new Date();
                    now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                    end = now.toISOString().slice(0,16);
                }
                durationText = calculateDuration(start, end);
            }
            
            const processSubmission = (imageBase64) => {
                const editId = document.getElementById('editTaskId').value;
                const usernames = selectedAssignees.map(id => employees.find(e => e.id == id).username).join(',');

                // Re-evaluate 'งานตก timeline' status if due date is changed to the future
                let finalStatus = status;
                if (finalStatus === 'งานตก timeline' && due) {
                    const now = new Date();
                    now.setHours(0,0,0,0);
                    const dueDate = new Date(due);
                    dueDate.setHours(0,0,0,0);
                    if (dueDate >= now) {
                        finalStatus = 'กำลังดำเนินการ';
                    }
                }

                const payload = {
                    username: usernames,
                    title: title,
                    description: description,
                    start_date: start,
                    end_date: end,
                    due_date: due,
                    duration: durationText,
                    routine_config: JSON.stringify(routineConfig),
                    status: finalStatus,
                    assigned_by: assigner,
                    main_eval_topic: document.getElementById('mainEvalTopic').value,
                    sub_eval_topic: document.getElementById('subEvalTopic').value,
                    category: category,
                  development_type: devType,
                    image: imageBase64
                };

                let promise;
                if (editId) {
                    payload.id = editId;
                    promise = fetch('index.php?action=edit_task', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload)
                    }).then(r => r.text()).then(text => {
                        try { return JSON.parse(text); }
                        catch(e) { throw new Error("Invalid Server Response: " + text.substring(0, 200)); }
                    });
                } else {
                    payload.received_date = new Date().toISOString().split('T')[0];
                    promise = fetch('index.php?action=create_task', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload)
                    }).then(r => r.text()).then(text => {
                        try { return JSON.parse(text); }
                        catch(e) { throw new Error("Invalid Server Response: " + text.substring(0, 200)); }
                    });
                }

                Promise.all([promise]).then(results => {
                    const hasError = results.some(r => r.status !== 'success');
                    closeAddTaskModal();
                    if (hasError) {
                        alert('มีข้อผิดพลาดบางรายการในการบันทึกข้อมูลแก้ไข: ' + JSON.stringify(results));
                    } else {
                        alert('แก้ไข/เพิ่มข้อมูลสำเร็จ!');
                    }
                    window.location.reload();
                }).catch(err => {
                    alert('เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์: ' + err);
                });
            };

            if (imageInput.files && imageInput.files[0]) {
                const reader = new FileReader();
                reader.onload = function(evt) {
                    processSubmission(evt.target.result);
                };
                reader.readAsDataURL(imageInput.files[0]);
            } else {
                processSubmission('');
            }
        }

        // --------------------------------------------------------
        // View Task Modal Logic
        // --------------------------------------------------------
        
        function isMyTask(task) {
            if (task.user_ids && task.user_ids.some(id => Number(id) === Number(loggedInUserId))) return true;
            
            const cleanMyName = loggedInUserName.replace(/^(นาย|นาง|น\.ส\.|นางสาว|ดร\.|นพ\.|พญ\.)\s*/, '').trim().split(' ')[0];
            const taskUsernames = task.username || '';
            const empNames = (task.user_ids || []).map(uid => {
                const e = employees.find(em => String(em.id) === String(uid));
                return e ? e.name : '';
            }).join(' ');
            
            if (taskUsernames.includes(cleanMyName) || empNames.includes(cleanMyName) || taskUsernames === '<?= $currentUserUsername ?>') return true;
            
            return false;
        }

        function checkTaskOwnership(task) {
            const isCurrentUserAdmin = loggedInUserName.includes('ธนากร พงษ์ปลื้ม') || loggedInUserName.includes('ธนพล แก้วคำปา') || loggedInUserName.includes('ปาณิสรา เดียวตระกูล');
            if (isCurrentUserAdmin) return true;
            return isMyTask(task);
        }

        function viewTaskDetails(taskId, groupedUserIds = null, groupedTaskIds = null) {
            const task = allTasks.find(t => t.id == taskId);
            if (!task) return;
            
            if (groupedUserIds) {
                task.user_ids = groupedUserIds;
            } else if (!task.user_ids) {
                // If clicked from timeline where it's not grouped
                task.user_ids = [task.user_id];
            }
            if (groupedTaskIds) {
                task.task_ids = groupedTaskIds;
            }

            const empName = (task.user_ids || []).map(uid => {
                const e = employees.find(em => String(em.id) === String(uid));
                return e ? e.name : '';
            }).filter(n => n).join(', ') || 'ไม่ระบุ';
            
            let statusColor = '#64748b';
            let statusBg = '#f1f5f9';
            let statusIcon = 'fa-clock';
            
            if (task.status === 'เสร็จแล้ว') { statusColor = '#10b981'; statusBg = 'rgba(16, 185, 129, 0.1)'; statusIcon = 'fa-circle-check'; }
            else if (task.status === 'กำลังดำเนินการ') { statusColor = '#3b82f6'; statusBg = 'rgba(59, 130, 246, 0.1)'; statusIcon = 'fa-spinner'; }
            else if (task.status === 'งานตก timeline') { statusColor = '#ef4444'; statusBg = 'rgba(239, 68, 68, 0.1)'; statusIcon = 'fa-triangle-exclamation'; }
            else if (task.status === 'งานพัฒนาแล้วไม่ได้ใช้จริง') { statusColor = '#f59e0b'; statusBg = 'rgba(245, 158, 11, 0.1)'; statusIcon = 'fa-box-archive'; }
            
            const sourceClass = task.type === 'helpdesk' ? 'source-helpdesk' : 'source-manual';
            const sourceText = task.type === 'helpdesk' ? 'Helpdesk' : 'เพิ่มเอง';

                let dueHtml = '';
                if (task.due_date) {
                    let dueColor = 'var(--text-main)';
                    if (task.status !== 'เสร็จแล้ว') {
                        const now = new Date();
                        const dueDate = new Date(task.due_date);
                        dueDate.setHours(0,0,0,0);
                        const n = new Date(now);
                        n.setHours(0,0,0,0);
                        const diffHours = (dueDate - n) / 3600000;
                        if (diffHours < 0) dueColor = '#ef4444';
                        else if (diffHours <= 24) dueColor = '#f59e0b';
                    }
                    
                    dueHtml = `
                        <div style="border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px;">
                            <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; margin-bottom: 4px;">กำหนดส่ง</div>
                            <div style="color: ${dueColor}; font-weight: bold; font-size: 14px; line-height: 1.4;">${formatThaiDate(task.due_date)}</div>
                        </div>
                    `;
                }
                
                let imageHtml = '';
                if (task.image && task.image !== '') {
                    if (task.image.startsWith('data:image/') || task.image.match(/\.(jpeg|jpg|gif|png)$/i)) {
                        imageHtml = `
                            <div style="margin-bottom: 20px;">
                                <div style="color: var(--text-secondary); font-weight: 600; font-size: 14px; margin-bottom: 8px;">ไฟล์แนบ (รูปภาพ):</div>
                                <a href="${task.image}" target="_blank" style="display: block; text-decoration: none;">
                                <div style="text-align: center; background: #f8fafc; border-radius: 8px; border: 1px solid #e2e8f0; padding: 8px; cursor: pointer; transition: background 0.2s;" onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f8fafc'">
                                    <img src="${task.image}" style="max-width: 100%; max-height: 400px; border-radius: 4px; object-fit: contain;" onerror="this.parentElement.parentElement.style.display='none'">
                                </div>
                                <div style="text-align: center; font-size: 12px; color: #64748b; margin-top: 6px;">
                                    <i class="fa-solid fa-magnifying-glass-plus"></i> คลิกที่รูปเพื่อเปิดดูขนาดเต็ม
                                </div>
                                </a>
                            </div>
                        `;
                    } else {
                        imageHtml = `
                            <div style="margin-bottom: 20px;">
                                <div style="color: var(--text-secondary); font-weight: 600; font-size: 14px; margin-bottom: 8px;">ไฟล์แนบ:</div>
                                <div style="background: #f8fafc; border-radius: 8px; border: 1px solid #e2e8f0; padding: 12px; display: flex; align-items: center; gap: 12px;">
                                    <i class="fa-solid fa-file-lines" style="color: var(--sidebar-bg); font-size: 24px;"></i>
                                    <a href="${task.image}" target="_blank" style="color: var(--sidebar-bg); text-decoration: none; font-weight: 600;">เปิดดูไฟล์แนบ</a>
                                </div>
                            </div>
                        `;
                    }
                }

            let html = `
                <div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-start; gap: 15px;">
                    <div>
                        <h4 style="font-size: 18px; color: var(--text-main); margin-bottom: 8px;">${task.title}</h4>
                        <span class="source-badge ${sourceClass}" style="margin-left: 0;">${sourceText}</span>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 8px; align-items: flex-end;">
                        <select class="form-select" onchange="updateTaskStatus(${task.id}, this.value)" style="font-size: 13px; font-weight: 600; padding: 6px 12px; border-radius: 20px; border: 1px solid #e2e8f0; background-color: #f8fafc; cursor: pointer; width: 150px;">
                             <option value="สิ่งที่รอดำเนินการ" ${task.status === 'สิ่งที่รอดำเนินการ' ? 'selected' : ''}>สิ่งที่รอดำเนินการ</option>
                             <option value="กำลังดำเนินการ" ${task.status === 'กำลังดำเนินการ' ? 'selected' : ''}>กำลังดำเนินการ</option>
                             <option value="งาน MA" ${task.status === 'งาน MA' ? 'selected' : ''}>งาน MA</option>
                             <option value="เสร็จแล้ว" ${task.status === 'เสร็จแล้ว' ? 'selected' : ''}>เสร็จแล้ว</option>
                             <option value="งานตก timeline" ${task.status === 'งานตก timeline' ? 'selected' : ''}>งานตก timeline</option>
                             <option value="งานพัฒนาแล้วไม่ได้ใช้จริง" ${task.status === 'งานพัฒนาแล้วไม่ได้ใช้จริง' ? 'selected' : ''}>พัฒนาแล้วไม่ได้ใช้จริง</option>
                        </select>
                    </div>
                </div>
                
                <div style="background: var(--primary-bg); border-radius: 12px; padding: 16px; margin-bottom: 20px;">
                    <div style="display: grid; grid-template-columns: 130px 1fr; gap: 12px; font-size: 14px; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px dashed #cbd5e1;">
                        <div style="color: var(--text-secondary); font-weight: 600;">ผู้รับผิดชอบ:</div>
                        <div style="color: var(--text-main); font-weight: 500;">${empName}</div>
                        
                        <div style="color: var(--text-secondary); font-weight: 600;">ผู้มอบหมายงาน:</div>
                        <div style="color: var(--text-main);">${(!task.assigned_by || task.assigned_by === 'selectedCount' || task.assigned_by === '???????' || task.assigned_by === '-') ? 'ไม่ระบุ' : task.assigned_by}</div>
                        
                        <div style="color: var(--text-secondary); font-weight: 600;">ระบบงาน:</div>
                          <div style="color: var(--text-main);">${(!task.development_type || task.development_type === '-') ? 'ไม่ระบุ' : task.development_type}</div>
                          
                          <div style="color: var(--text-secondary); font-weight: 600;">หัวข้อการประเมินหลัก:</div>
                        <div style="color: var(--text-main);">${task.main_eval_topic || '-'}</div>
                        
                        <div style="color: var(--text-secondary); font-weight: 600;">หัวข้อการประเมินย่อย:</div>
                        <div style="color: var(--text-main);">${task.sub_eval_topic || '-'}</div>

                        <div style="color: var(--text-secondary); font-weight: 600;">ประเภทงาน:</div>
                        <div style="color: var(--text-main); font-weight: 600; color: #4338ca;">${task.category ? task.category.toUpperCase() : 'SUPPORT'}</div>
                        
                        <div style="color: var(--text-secondary); font-weight: 600;">วันที่บันทึก:</div>
                        <div style="color: var(--text-main);">${formatThaiDate(task.received_date)}</div>
                    </div>
                    <div>
${task.routine_config && task.routine_config !== '[]' && task.routine_config !== 'null' ? `
                        <div style="margin-bottom: 12px;">
                            <div style="color: var(--text-secondary); font-weight: 600; font-size: 14px; margin-bottom: 8px;">รอบการทำงาน (Routine):</div>
                            <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                                ${(() => {
                                    try { 
                                        return JSON.parse(task.routine_config).map(r => `<span style="background: #e0e7ff; color: #4338ca; padding: 4px 8px; border-radius: 4px; font-size: 12px; font-weight: 600;">${r}</span>`).join(''); 
                                    } catch(e) { return ''; }
                                })()}
                            </div>
                        </div>` : ''}
                        <div style="color: var(--text-secondary); font-weight: 600; font-size: 14px; margin-bottom: 4px;">รายละเอียดเพิ่มเติม:</div>
                        <div style="color: var(--text-main); font-size: 14px; line-height: 1.5; white-space: pre-wrap;">${task.description ? task.description : '- ไม่มีรายละเอียดระบุไว้ -'}</div>
                    </div>
                </div>
                
                ${imageHtml}
                
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 16px;">
                    <div style="border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px;">
                        <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; margin-bottom: 4px;">วันที่เริ่มต้น</div>
                        <div style="color: var(--text-main); font-weight: 500; font-size: 14px; line-height: 1.4;">${formatThaiDate(task.start_date)}</div>
                    </div>
                    <div style="border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px;">
                        <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; margin-bottom: 4px;">วันที่เสร็จสิ้น</div>
                        <div style="color: var(--text-main); font-weight: 500; font-size: 14px; line-height: 1.4;">${task.end_date && task.end_date !== '' ? formatThaiDate(task.end_date) : '- ยังไม่ระบุ -'}</div>
                    </div>
                    ${dueHtml}
                </div>
                
                <div style="margin-top: 16px; text-align: right; color: var(--sidebar-bg); font-weight: 600; font-size: 15px;">
                    <i class="fa-solid fa-stopwatch" style="margin-right: 4px;"></i> ระยะเวลาดำเนินการ: ${(task.duration === "0 นาที" && task.start_date && task.end_date) ? calculateDuration(task.start_date, task.end_date) : task.duration}
                </div>
                `;

            let commentsSection = `
                <div style="margin-top: 24px; padding-top: 24px; border-top: 1px solid #e2e8f0;">
                    <h5 style="font-size: 16px; font-weight: 600; color: var(--text-main); margin-bottom: 16px;"><i class="fa-regular fa-comments"></i> ความคิดเห็น (${task.comments ? task.comments.length : 0})</h5>
                    
                    <div style="max-height: 300px; overflow-y: auto; padding-right: 8px; margin-bottom: 16px; display: flex; flex-direction: column; gap: 12px;">
            `;
            
            if (task.comments && task.comments.length > 0) {
                task.comments.forEach(c => {
                    const commenter = employees.find(e => Number(e.id) === Number(c.user_id)) || {name: c.user_name || 'Unknown'};
                    const cInitials = commenter.name.replace(/[^ก-๙a-zA-Z]/g, '').substring(0, 2);
                    let cImageHtml = '';
                    if (c.image && c.image !== '') {
                        if (c.image.startsWith('data:image/') || c.image.match(/\.(jpeg|jpg|gif|png)$/i)) {
                            cImageHtml = `
                            <div style="margin-top: 8px;">
                                <a href="${c.image}" target="_blank" rel="noopener noreferrer" title="คลิกเพื่อดูรูปขนาดเต็ม" style="display: block;">
                                    <img src="${c.image}" alt="รูปภาพแนบในความคิดเห็น" style="max-width: 100%; border-radius: 8px; border: 1px solid #e2e8f0; cursor: zoom-in;" onerror="this.parentElement.parentElement.style.display='none'">
                                </a>
                                <div style="margin-top: 4px; color: var(--text-secondary); font-size: 12px; text-align: center;">คลิกที่รูปเพื่อดูขนาดเต็ม</div>
                            </div>`;
                        } else {
                            cImageHtml = `
                            <div style="margin-top: 8px; padding: 8px 12px; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; display: inline-flex; align-items: center; gap: 8px;">
                                <i class="fa-solid fa-file-lines" style="color: var(--sidebar-bg);"></i>
                                <a href="${c.image}" target="_blank" style="color: var(--sidebar-bg); text-decoration: none; font-size: 13px; font-weight: 500;">เปิดดูไฟล์แนบ</a>
                            </div>`;
                        }
                    }
                    commentsSection += `
                        <div style="display: flex; gap: 12px;">
                            <div class="kanban-avatar" style="flex-shrink: 0;" title="${commenter.name}">${cInitials}</div>
                            <div style="background: #f8fafc; padding: 12px; border-radius: 12px; flex-grow: 1; border: 1px solid #e2e8f0;">
                                <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
                                    <span style="font-weight: 600; font-size: 13px; color: var(--text-main);">${commenter.name}</span>
                                    <div style="display: flex; align-items: center; gap: 8px;">
                                        <span style="font-size: 11px; color: var(--text-secondary);">${formatThaiDateTime(c.timestamp)}</span>
                                        ${(Number(c.user_id) === Number(loggedInUserId) || commenter.name.includes(loggedInUserName.replace(/^(นาย|นาง|น\.ส\.|นางสาว|ดร\.|นพ\.|พญ\.)\s*/, '').trim().split(' ')[0])) ? `<span style="cursor: pointer; color: #ef4444; font-size: 12px;" onclick="deleteComment(${task.id}, ${c.id})" title="ลบความคิดเห็น"><i class="fa-solid fa-trash-can"></i></span>` : ''}
                                    </div>
                                </div>
                                <div style="font-size: 14px; color: var(--text-main); white-space: pre-wrap; line-height: 1.4;">${c.text}</div>
                                ${cImageHtml}
                            </div>
                        </div>
                    `;
                });
            } else {
                commentsSection += `<div style="text-align: center; color: var(--text-secondary); font-size: 14px; padding: 20px 0;">ยังไม่มีความคิดเห็น</div>`;
            }
            
            commentsSection += `
                    </div>
                    
                    <div style="display: flex; gap: 12px; align-items: flex-start;">
                          <?php
                          $nameForInitials = str_replace(['นาย','นาง','นางสาว','น.ส.','ว่าที่ร้อยตรี','ดร.','รศ.','ผศ.','ศ.'], '', $loggedInUserName);
                          $initials = mb_substr(trim($nameForInitials), 0, 2, 'UTF-8');
                          ?>
                          <div class="kanban-avatar" style="flex-shrink: 0;" title="<?= $loggedInUserName ?>"><?= $initials ?></div>
                          <div style="flex-grow: 1;">
                              <div style="font-size: 13px; font-weight: 600; color: var(--text-main); margin-bottom: 6px;"><?= $loggedInUserName ?></div>
                              <textarea id="newCommentText" class="form-input" rows="2" placeholder="พิมพ์ความคิดเห็นของคุณที่นี่..." style="margin-bottom: 8px; resize: none;"></textarea>
                            <div style="display: flex; justify-content: space-between; align-items: center;">
                                <div>
                                    <label for="newCommentImage" style="cursor: pointer; color: var(--sidebar-bg); font-size: 14px; display: inline-flex; align-items: center; gap: 4px; padding: 6px 10px; border-radius: 6px; background: #eff6ff;">
                                        <i class="fa-solid fa-paperclip"></i> แนบไฟล์
                                    </label>
                                    <input type="file" id="newCommentImage" style="display: none;" accept=".png,.jpeg,.jpg,.pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.txt" onchange="document.getElementById('commentImageName').textContent = this.files[0] ? this.files[0].name : ''">
                                    <span id="commentImageName" style="font-size: 12px; color: var(--text-secondary); margin-left: 8px;"></span>
                                </div>
                                <button type="button" class="btn-primary" onclick="postComment(${task.id})" style="padding: 6px 16px; font-size: 13px;">ส่งความคิดเห็น</button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            document.getElementById('viewTaskBody').innerHTML = html + commentsSection;
            
            // Add edit and delete buttons to footer
            
            let canEdit = checkTaskOwnership(task) && task.type !== 'helpdesk';

            if (canEdit) {
                document.getElementById('viewTaskFooterLeft').innerHTML = `
                    <button type="button" class="btn-secondary" style="background-color: #f1f5f9; color: var(--sidebar-bg); margin-right: 8px;" onclick="editTask(${task.id})">
                        <i class="fa-solid fa-pen"></i> แก้ไข
                    </button>
                    <button type="button" class="btn-secondary" style="background-color: #fee2e2; color: #ef4444;" onclick="deleteTask(${task.id})">
                        <i class="fa-solid fa-trash-can"></i> ลบภาระงาน
                    </button>
                `;
            } else {
                document.getElementById('viewTaskFooterLeft').innerHTML = '';
            }

            
            document.getElementById('viewTaskModal').classList.add('active');
        }

        function updateTaskPriority(taskId, newPriority) {

            const task = allTasks.find(t => t.id == taskId);
            if (!checkTaskOwnership(task)) {
                alert('คุณไม่มีสิทธิ์แก้ไขหรือลบงานของผู้อื่น');
                renderKanbanBoard();
                return;
            }

            const taskIndex = allTasks.findIndex(t => t.id == taskId);
            if (taskIndex !== -1) {
                allTasks[taskIndex].priority = newPriority;
                renderKanbanBoard();
            }
        }

        function updateTaskStatus(taskId, newStatus) {

            const task = allTasks.find(t => t.id == taskId);
            if (!checkTaskOwnership(task)) {
                alert('คุณไม่มีสิทธิ์แก้ไขหรือลบงานของผู้อื่น');
                renderKanbanBoard();
                return;
            }

            const taskIndex = allTasks.findIndex(t => t.id == taskId);
            if (taskIndex !== -1) {
                const taskIdsToUpdate = task.task_ids ? task.task_ids : [task.id];
                
                // Block changing status if already completed
                if (task.status === 'เสร็จแล้ว' && newStatus !== 'เสร็จแล้ว') {
                    alert('ไม่สามารถเปลี่ยนสถานะงานที่เสร็จแล้วได้ หากต้องการทำเพิ่มหรือแก้ไข กรุณาสร้างงานใหม่ (Add Task) แทนครับ');
                    // Revert dropdown
                    document.querySelector('select[onchange^="updateTaskStatus(' + taskId + '"]').value = 'เสร็จแล้ว';
                    return;
                }
                
                task.status = newStatus;
                
                if (newStatus === 'เสร็จแล้ว') {
                    if (!task.end_date || task.end_date === '') {
                        const now = new Date();
                        now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                        task.end_date = now.toISOString().slice(0,16);
                        task.duration = calculateDuration(task.start_date, task.end_date);
                    }
                } else {
                    task.end_date = '';
                    task.duration = '-';
                }

                // Update local state for ALL grouped tasks
                let newEndDate = task.end_date;
                let newDuration = task.duration;
                taskIdsToUpdate.forEach(id => {
                    const idx = allTasks.findIndex(t => t.id == id);
                    if (idx !== -1) {
                        allTasks[idx].status = newStatus;
                        allTasks[idx].end_date = newEndDate;
                        allTasks[idx].duration = newDuration;
                    }
                });
                
                const promises = taskIdsToUpdate.map(id => 
                    fetch('index.php?action=update_status', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            id: id,
                            status: task.status,
                            end_date: task.end_date,
                            duration: task.duration
                        })
                    }).then(res => res.json())
                );
                
                Promise.all(promises).then(results => {
                    const hasError = results.find(r => r.status !== 'success');
                    if (!hasError) {
                        renderKanbanBoard();
                        if (document.getElementById('viewTaskModal').classList.contains('active')) {
                            viewTaskDetails(taskId);
                        }
                    } else {
                        alert('เกิดข้อผิดพลาดในการอัปเดตสถานะ: ' + hasError.message);
                    }
                }).catch(err => {
                    alert('เชื่อมต่อเซิร์ฟเวอร์ไม่ได้: ' + err);
                });
            }
        }

        function deleteTask(taskId) {

            const task = allTasks.find(t => t.id == taskId);
            if (!checkTaskOwnership(task)) {
                alert('คุณไม่มีสิทธิ์แก้ไขหรือลบงานของผู้อื่น');
                renderKanbanBoard();
                return;
            }

            if (confirm('คุณแน่ใจหรือไม่ว่าต้องการลบภาระงานนี้? ข้อมูลที่ลบจะไม่สามารถกู้คืนได้')) {
                const task = allTasks.find(t => t.id == taskId);
                if (!task) return;
                const taskIdsToDelete = task.task_ids ? task.task_ids : [task.id];
                
                const promises = taskIdsToDelete.map(id => 
                    fetch('index.php?action=delete_task', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ id: id })
                    }).then(res => res.json())
                );
                
                Promise.all(promises).then(results => {
                    const hasError = results.find(r => r.status !== 'success');
                    if (!hasError) {
                        allTasks = allTasks.filter(t => !taskIdsToDelete.includes(t.id));
                        closeViewTaskModal();
                        renderKanbanBoard();
                    } else {
                        alert('เกิดข้อผิดพลาดในการลบงาน: ' + hasError.message);
                    }
                }).catch(err => {
                    alert('เชื่อมต่อเซิร์ฟเวอร์ไม่ได้: ' + err);
                });
            }
        }

        function closeViewTaskModal() {
            document.getElementById('viewTaskModal').classList.remove('active');
        }

        function renderStatsCards(tasks) {
            const statsContainer = document.getElementById('dashboardStatsContainer');
            
            const total = tasks.length;
            const completed = tasks.filter(t => t.status === 'เสร็จแล้ว').length;
            const overdue = tasks.filter(t => {
                if(t.status === 'เสร็จแล้ว' || !t.due_date) return false;
                const d = new Date(t.due_date);
                d.setHours(0,0,0,0);
                const n = new Date();
                n.setHours(0,0,0,0);
                return d < n;
            }).length;

            const getStyle = (type) => {
                return currentStatFilter === type 
                    ? 'border: 2px solid var(--sidebar-bg); background: #f8fafc; cursor: pointer;' 
                    : 'border: 1px solid #e2e8f0; background: #fff; cursor: pointer; transition: all 0.2s;';
            };

            statsContainer.innerHTML = `
                <div class="card stat-card" onclick="setStatFilter('all')" style="padding: 8px 16px; margin: 0; display: flex; align-items: center; gap: 12px; ${getStyle('all')}" title="คลิกเพื่อดูงานทั้งหมด">
                    
                    <div>
                        <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600;">ภาระงานทั้งหมด</div>
                        <div style="font-size: 20px; font-weight: 700; color: var(--text-main); line-height: 1;">${total}</div>
                    </div>
                </div>
                <div class="card stat-card" onclick="setStatFilter('completed')" style="padding: 8px 16px; margin: 0; display: flex; align-items: center; gap: 12px; ${getStyle('completed')}" title="คลิกเพื่อกรองเฉพาะงานที่เสร็จสิ้นแล้ว">
                   
                    <div>
                        <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600;">เสร็จแล้ว</div>
                        <div style="font-size: 20px; font-weight: 700; color: #10b981; line-height: 1;">${completed}</div>
                    </div>
                </div>
                <div class="card stat-card" onclick="setStatFilter('overdue')" style="padding: 8px 16px; margin: 0; display: flex; align-items: center; gap: 12px; ${getStyle('overdue')}" title="คลิกเพื่อกรองเฉพาะงานที่ล่าช้า">
                    
                    <div>
                        <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600;">ล่าช้า (เลยกำหนด)</div>
                        <div style="font-size: 20px; font-weight: 700; color: #ef4444; line-height: 1;">${overdue}</div>
                    </div>
                </div>
            `;
        }

        
        function deleteComment(taskId, commentId) {
            if (!confirm('คุณต้องการลบความคิดเห็นนี้ใช่หรือไม่?')) return;

            fetch('index.php?action=delete_comment', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ comment_id: commentId })
            }).then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    // Update frontend state
                    const task = allTasks.find(t => t.id == taskId);
                    if (task && task.comments) {
                        task.comments = task.comments.filter(c => c.id !== commentId);
                    }
                    renderKanbanBoard();
                    viewTaskDetails(taskId); // refresh modal
                } else {
                    alert('เกิดข้อผิดพลาดในการลบความคิดเห็น');
                }
            }).catch(e => {
                console.error(e);
                alert('เกิดข้อผิดพลาดในการเชื่อมต่อ');
            });
        }

        function postComment(taskId) {
            const text = sanitizeText(document.getElementById('newCommentText').value.trim());
            const imageInput = document.getElementById('newCommentImage');
            
            if (!text && (!imageInput.files || imageInput.files.length === 0)) {
                alert('กรุณาพิมพ์ข้อความหรือแนบรูปภาพก่อนส่งความคิดเห็น');
                return;
            }
            
            const taskIndex = allTasks.findIndex(t => t.id === taskId);
            if (taskIndex === -1) return;
            
            const task = allTasks[taskIndex];
            if (!task.comments) task.comments = [];
            
            const now = new Date();
            now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
            const timestamp = now.toISOString().slice(0,16);
            
            const processPosting = (imageBase64) => {
                const payload = {
                    task_id: taskId,
                    user_id: loggedInUserId,
                    text: text,
                    image: imageBase64
                };
                
                // Save to server
                fetch('index.php?action=add_comment', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                }).then(res => res.json())
                .then(data => {
                    if (data.status === 'success') {
                        task.comments.push({
                            id: data.id,
                            user_id: loggedInUserId,
                            text: text,
                            image: data.image,
                            timestamp: data.timestamp || timestamp
                        });
                        renderKanbanBoard();
                        viewTaskDetails(taskId);
                    } else {
                        alert('เกิดข้อผิดพลาดในการบันทึกความคิดเห็น: ' + (data.message || 'ไม่ทราบสาเหตุ'));
                    }
                }).catch(err => {
                    console.error('Error saving comment:', err);
                    alert('ไม่สามารถบันทึกความคิดเห็นได้ กรุณาลองอีกครั้ง');
                });
            };
            
            if (imageInput.files && imageInput.files[0]) {
                const file = imageInput.files[0];
                if (file.size > 2 * 1024 * 1024) {
                    alert('ขนาดไฟล์รูปภาพต้องไม่เกิน 2MB');
                    return;
                }
                const reader = new FileReader();
                reader.onload = function(e) {
                    processPosting(e.target.result);
                };
                reader.readAsDataURL(file);
            } else {
                processPosting('');
            }
        }

        // Custom Multi-select functions
        function toggleMultiSelect() {
            const opts = document.getElementById('assigneeOptions');
            opts.style.display = opts.style.display === 'none' ? 'block' : 'none';
        }

        function updateSelectedCount() {
            const checkedBoxes = document.querySelectorAll('input[name="taskAssignees"]:checked');
            const countSpan = document.getElementById('selectedCount');
            if (checkedBoxes.length > 0) {
                const names = Array.from(checkedBoxes).map(cb => cb.getAttribute('data-name')).join(', ');
                countSpan.innerText = names;
                countSpan.style.whiteSpace = 'nowrap';
                countSpan.style.overflow = 'hidden';
                countSpan.style.textOverflow = 'ellipsis';
                countSpan.style.maxWidth = '300px';
                countSpan.style.display = 'inline-block';
            } else {
                countSpan.innerText = 'เลือกพนักงาน...';
                countSpan.style.whiteSpace = 'normal';
                countSpan.style.maxWidth = 'none';
                countSpan.style.display = 'inline';
            }
        }

        // Close custom dropdown when clicking outside
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.custom-multi-select')) {
                const opts = document.getElementById('assigneeOptions');
                if (opts) opts.style.display = 'none';
            }
        });
        
        // Calendar Logic
        function openCalendarModal() {
            document.getElementById('calendarModal').classList.add('active');
        }

        function closeCalendarModal() {
            document.getElementById('calendarModal').classList.remove('active');
        }

        // Timeline Logic
        let timelineInstance = null;
        
        function openTimelineModal() {
            document.getElementById('timelineModal').classList.add('active');
            
            // Populate employee filter if empty
            const empSelect = document.getElementById('timelineEmployeeFilter');
            if (empSelect.options.length <= 2) {
                employees.forEach(emp => {
                    const opt = document.createElement('option');
                    opt.value = emp.id;
                    opt.text = emp.name;
                    empSelect.appendChild(opt);
                });
            }
            
            // Render after modal is visible to get correct dimensions
            setTimeout(renderTimeline, 100);
        }

        function closeTimelineModal() {
            document.getElementById('timelineModal').classList.remove('active');
            if (timelineInstance) {
                timelineInstance.destroy();
                timelineInstance = null;
            }
        }
        
        function updateTimelineWindow(rangeType) {
            if (!timelineInstance) return;
            const now = new Date();
            let start, end;
            
            if (rangeType === 'today') {
                start = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 0, 0, 0);
                end = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 59);
                // add padding
                start.setHours(start.getHours() - 12);
                end.setHours(end.getHours() + 12);
            } else if (rangeType === 'week') {
                const day = now.getDay() || 7; 
                start = new Date(now);
                start.setHours(0,0,0,0);
                start.setDate(now.getDate() - day + 1); // Monday
                end = new Date(start);
                end.setDate(start.getDate() + 6); // Sunday
                end.setHours(23,59,59,999);
                
                start.setDate(start.getDate() - 1);
                end.setDate(end.getDate() + 1);
            } else if (rangeType === 'month') {
                start = new Date(now.getFullYear(), now.getMonth(), 1);
                end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
                
                start.setDate(start.getDate() - 3);
                end.setDate(end.getDate() + 3);
            } else if (rangeType === 'year') {
                start = new Date(now.getFullYear(), 0, 1);
                end = new Date(now.getFullYear(), 11, 31);
                
                start.setMonth(start.getMonth() - 1);
                end.setMonth(end.getMonth() + 1);
            }
            
            timelineInstance.setWindow(start, end);
        }

        function renderTimeline() {
            const container = document.getElementById('timelineVisualization');
            const empFilter = document.getElementById('timelineEmployeeFilter').value;
            
            let styleTag = document.getElementById('dynamicTimelineStyle');
            if (!styleTag) {
                styleTag = document.createElement('style');
                styleTag.id = 'dynamicTimelineStyle';
                document.head.appendChild(styleTag);
            }
            if (empFilter !== 'overview') {
                styleTag.innerHTML = '.vis-labelset { display: none !important; }';
            } else {
                styleTag.innerHTML = '';
            }
            
            const groups = new vis.DataSet();
            const items = new vis.DataSet();
            
            // Filter tasks by selected employee
            let displayTasks = allTasks;
            
            // Filter by Category first
            const categoryFilter = document.getElementById('filterCategory').value;
            if (categoryFilter && categoryFilter !== 'all') {
                displayTasks = displayTasks.filter(t => t.category === categoryFilter);
            }
            
            let validEmpIds = [];
            if (empFilter !== 'overview' && empFilter !== 'all') {
                const empId = String(empFilter);
                displayTasks = displayTasks.filter(t => t.user_ids && t.user_ids.some(uid => String(uid) === String(empFilter)));
                validEmpIds.push(empId);
            } else {
                employees.forEach(e => validEmpIds.push(e.id));
                validEmpIds.push('unassigned');
            }

                        // Create Groups (One row per employee)
            validEmpIds.forEach(id => {
                let name = 'ผู้รับผิดชอบ';
                if (id !== 'unassigned') {
                    const emp = employees.find(e => String(e.id) === String(id));
                    if (emp) name = emp.name;
                }
                groups.add({
                    id: String(id),
                    content: `<div style="font-size: 13px; font-weight: 600; width: 140px; white-space: normal; line-height: 1.3;">${name}</div>`
                });
            });
            
            displayTasks.forEach((task, index) => {
                if (!task.start_date) return;
                
                let start = new Date(task.start_date);
                let end = null;
                let type = 'point';
                let className = '';
                
                const d2 = task.due_date ? new Date(task.due_date) : null;
                const n2 = new Date(); 
                if (d2) d2.setHours(0,0,0,0);
                n2.setHours(0,0,0,0);
                
                const isOverdue = task.status !== 'เสร็จแล้ว' && d2 && d2 < n2;

                if (isOverdue || task.status === 'งานตก timeline') {
                    className = 'tl-overdue';
                } else if (task.status === 'เสร็จแล้ว') {
                    className = 'tl-done';
                } else if (task.status === 'กำลังดำเนินการ') {
                    className = 'tl-doing';
                } else if (task.status === 'งาน MA') {
                    className = 'tl-ma';
                } else if (task.status === 'งานแฟ้มค้าง') {
                    className = 'tl-pending';
                } else {
                    className = 'tl-todo';
                }

                if (task.status === 'เสร็จแล้ว' && task.end_date) {
                    end = new Date(task.end_date);
                    type = 'range';
                } else if (task.due_date) {
                    end = new Date(task.due_date);
                    type = 'range';
                }
                
                if (type === 'range' && start.getTime() === end.getTime()) {
                    end = new Date(start.getTime() + 60*60*1000);
                }

                // Get assignees names
                const assignees = (task.user_ids || []).map(id => employees.find(e => e.id === id)).filter(Boolean);
                const empNames = assignees.map(a => a.name).join(', ');

                const tooltipTitle = `ชื่องาน: ${task.title}\nผู้รับผิดชอบ: ${empNames}\nเริ่ม: ${formatThaiDate(task.start_date)}\nสิ้นสุด: ${end ? formatThaiDate(end) : '-'}\nสเตตัส: ${task.status}`;

                let taskAssigneeIds = task.user_ids || [];
                if (taskAssigneeIds.length === 0) taskAssigneeIds = ['unassigned'];

                taskAssigneeIds.forEach(uid => {
                    if (validEmpIds.some(vid => String(vid) === String(uid))) {
                        items.add({
                            id: task.id + '_' + uid,
                            group: String(uid),
                            content: task.title,
                            start: start,
                            end: end,
                            type: type,
                            className: className,
                            title: tooltipTitle
                        });
                    }
                });
            });
            
            if (timelineInstance) {
                timelineInstance.destroy();
                timelineInstance = null;
            }
            
            const windowFilter = document.querySelector('select[onchange^="updateTimelineWindow"]').value;
            const now = new Date();
            let optStart, optEnd;
            
            if (windowFilter === 'today') {
                optStart = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 0, 0, 0);
                optEnd = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 59);
                optStart.setHours(optStart.getHours() - 12);
                optEnd.setHours(optEnd.getHours() + 12);
            } else if (windowFilter === 'week') {
                const day = now.getDay() || 7; 
                optStart = new Date(now);
                optStart.setHours(0,0,0,0);
                optStart.setDate(now.getDate() - day + 1);
                optEnd = new Date(optStart);
                optEnd.setDate(optStart.getDate() + 6);
                optEnd.setHours(23,59,59,999);
                optStart.setDate(optStart.getDate() - 1);
                optEnd.setDate(optEnd.getDate() + 1);
            } else if (windowFilter === 'month') {
                optStart = new Date(now.getFullYear(), now.getMonth(), 1);
                optEnd = new Date(now.getFullYear(), now.getMonth() + 1, 0);
                optStart.setDate(optStart.getDate() - 3);
                optEnd.setDate(optEnd.getDate() + 3);
            } else if (windowFilter === 'year') {
                optStart = new Date(now.getFullYear(), 0, 1);
                optEnd = new Date(now.getFullYear(), 11, 31);
                optStart.setMonth(optStart.getMonth() - 1);
                optEnd.setMonth(optEnd.getMonth() + 1);
            }

            const options = {
                locale: 'th',
                zoomMin: 1000 * 60 * 60 * 24, // 1 day
                zoomMax: 1000 * 60 * 60 * 24 * 31 * 12, // 1 year
                orientation: 'top',
                margin: { item: 10, axis: 5 },
                stack: true,
                height: '100%', 
                verticalScroll: true, 
                zoomKey: 'ctrlKey',
                start: optStart,
                end: optEnd
            };
timelineInstance = new vis.Timeline(container, items, groups, options);
            
            timelineInstance.on('select', function (properties) {
                if (properties.items && properties.items.length > 0) {
                    const itemId = properties.items[0];
                    const t = allTasks.find(t => t.id == itemId);
                    if (t) {
                        viewTaskDetails(itemId);
                    }
                }
            });
            
            
        }

        // KPI Logic
        function closeKPIModal() {
            document.getElementById('kpiModal').classList.remove('active');
        }

        function openKPIModal() {
            calculateKPI();
            document.getElementById('kpiModal').classList.add('active');
        }

        function calculateKPI() {
            const kpiData = [];
            const filterVal = document.getElementById('filterMonthYear').value;
            let currentTasks = allTasks;
            
            // กรองเดือนถ้ามีการเลือกไว้
            if (filterVal) {
                const [fYear, fMonth] = filterVal.split('-');
                currentTasks = currentTasks.filter(task => {
                    const taskDate = new Date(task.received_date);
                    return taskDate.getFullYear() === parseInt(fYear) && (taskDate.getMonth() + 1) === parseInt(fMonth);
                });
            }

            const now = new Date();
            let totalTeamTasks = 0;

            employees.forEach(emp => {
                const empTasks = currentTasks.filter(t => t.user_ids && t.user_ids.includes(emp.id));
                const total = empTasks.length;
                totalTeamTasks += total;
                
                const completedTasks = empTasks.filter(t => t.status === 'เสร็จแล้ว');
                const completedCount = completedTasks.length;
                
                let onTimeCount = 0;
                let overdueCount = 0;
                
                // คำนวณตรงเวลา/ล่าช้า เฉพาะงานที่เสร็จแล้วหรือเลยกำหนดไปแล้ว
                empTasks.forEach(t => {
                    if (t.due_date) {
                        const dueDate = new Date(t.due_date);
                        if (t.status === 'เสร็จแล้ว') {
                            // ตรวจสอบจากเวลาที่ทำเสร็จ (สมมติว่าดูจากเวลาล่าสุดใน comment หรือใช้ completion date ถ้าระบบมีเก็บ)
                            // ในที่นี้เพื่อความง่าย หากเสร็จแล้วและยังไม่เลยกำหนดตอนบันทึก ถือว่าตรงเวลา
                            // ถ้าอยากให้แม่นยำต้องเก็บ completed_date ของงาน แต่ตอนนี้เราจะเทียบกับ Now ถ้าทำเสร็จก่อน Now ถือว่าผ่าน
                            // แต่จริงๆ ต้องเช็คว่าตอนที่เปลี่ยนสถานะเป็น "เสร็จแล้ว" เลย due_date ไหม. 
                            // ถ้าระบบไม่ได้เก็บ ให้ถือว่าเสร็จตรงเวลาไว้ก่อน หากระบบเคยแจ้ง overdue ค่อยปรับเป็นล่าช้า
                            onTimeCount++; 
                        } else {
                            const n = new Date(now); n.setHours(0,0,0,0);
                            const d = new Date(dueDate); d.setHours(0,0,0,0);
                            if (d < n) {
                                overdueCount++;
                            }
                        }
                    }
                });
                
                // ปรับปรุง logic: งานล่าช้า (นับทั้งเสร็จล่าช้า และยังไม่เสร็จแต่เลยกำหนด)
                // เนื่องจากปัจจุบันเราไม่มีวันที่ทำเสร็จเป๊ะๆ ให้คำนวณ overdue จากที่ยังไม่เสร็จแล้วเลยกำหนด
                
                // สูตร KPI: (Completed / Total * 40) + (OnTime / (OnTime+Overdue) * 60)
                let score = 0;
                if (total > 0) {
                    const completionScore = (completedCount / total) * 40;
                    
                    const totalEvaluated = onTimeCount + overdueCount;
                    let timelinessScore = 60; // ถ้าไม่มี due date ให้คะแนนเต็มส่วนนี้
                    if (totalEvaluated > 0) {
                        timelinessScore = (onTimeCount / totalEvaluated) * 60;
                    }
                    score = completionScore + timelinessScore;
                } else {
                    score = 0; // ไม่มีงาน
                }
                
                let grade = '';
                let gradeColor = '';
                if (total === 0) {
                    grade = 'ไม่มีข้อมูล'; gradeColor = '#94a3b8';
                } else if (score >= 90) {
                    grade = 'ดีเยี่ยม'; gradeColor = '#10b981';
                } else if (score >= 70) {
                    grade = 'ดี'; gradeColor = '#3b82f6';
                } else if (score >= 50) {
                    grade = 'พอใช้'; gradeColor = '#f59e0b';
                } else {
                    grade = 'ต้องปรับปรุง'; gradeColor = '#ef4444';
                }
                
                kpiData.push({
                    id: emp.id,
                    name: emp.name,
                    total: total,
                    completed: completedCount,
                    onTime: onTimeCount,
                    overdue: overdueCount,
                    score: score.toFixed(1),
                    grade: grade,
                    gradeColor: gradeColor
                });
            });

            // เรียงตามคะแนน
            kpiData.sort((a, b) => b.score - a.score);

            // Render Table
            let html = '';
            kpiData.forEach(d => {
                html += `
                    <tr onclick="filterBoardByEmployee(${d.id})" title="คลิกเพื่อดูงานของ ${d.name}">
                        <td style="font-weight: 600;">${d.name}</td>
                        <td style="text-align: center;">${d.total}</td>
                        <td style="text-align: center; color: #10b981;">${d.completed}</td>
                        <td style="text-align: center; color: #3b82f6;">${d.onTime}</td>
                        <td style="text-align: center; color: #ef4444;">${d.overdue}</td>
                        <td style="text-align: center; font-weight: bold;">${d.score}%</td>
                        <td style="text-align: center;">
                            <span style="background: ${d.gradeColor}20; color: ${d.gradeColor}; padding: 4px 10px; border-radius: 12px; font-size: 12px; font-weight: 600;">
                                ${d.grade}
                            </span>
                        </td>
                    </tr>
                `;
            });
            document.getElementById('kpiTableBody').innerHTML = html;

            // Render Summary
            const avgTasks = (totalTeamTasks / employees.length).toFixed(1);
            let topPerformers = kpiData.filter(d => d.score >= 90 && d.total > 0).map(d => d.name).join(', ');
            if (!topPerformers) topPerformers = "-";
            
            let timeText = filterVal ? `ประจำเดือน ${filterVal}` : `ทั้งหมด (ตั้งแต่เริ่มใช้งาน)`;

            document.getElementById('kpiSummary').innerHTML = `
                <div style="display: flex; gap: 24px; flex-wrap: wrap;">
                    <div>
                        <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; text-transform: uppercase;">ช่วงเวลาที่ประเมิน</div>
                        <div style="font-size: 16px; font-weight: 700; color: var(--sidebar-bg);">${timeText}</div>
                    </div>
                    <div>
                        <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; text-transform: uppercase;">ปริมาณงานเฉลี่ยของทีม</div>
                        <div style="font-size: 16px; font-weight: 700; color: var(--text-main);">${avgTasks} งาน/คน</div>
                    </div>
                    <div>
                        <div style="color: var(--text-secondary); font-size: 12px; font-weight: 600; text-transform: uppercase;">พนักงานที่ผลงานเด่น (ดีเยี่ยม)</div>
                        <div style="font-size: 16px; font-weight: 700; color: #10b981;">${topPerformers}</div>
                    </div>
                </div>
                <div style="margin-top: 12px; font-size: 13px; color: var(--text-secondary);">
                    * <b>เกณฑ์การประเมิน:</b> คำนวณจากเปอร์เซ็นต์ความสำเร็จของงาน (40%) และความตรงต่อเวลา (60%) 
                </div>
            `;

            // Render Chart
            if (window.kpiChartInstance) {
                window.kpiChartInstance.destroy();
            }
            
            const ctx = document.getElementById('kpiChart').getContext('2d');
            window.kpiChartInstance = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: kpiData.map(d => d.name),
                    datasets: [
                        {
                            label: 'คะแนน KPI (%)',
                            data: kpiData.map(d => d.score),
                            backgroundColor: kpiData.map(d => d.score >= 90 ? '#10b981' : (d.score >= 70 ? '#3b82f6' : (d.score >= 50 ? '#f59e0b' : '#ef4444'))),
                            borderRadius: 6,
                            barPercentage: 0.6
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    onClick: (event, elements) => {
                        if (elements.length > 0) {
                            const index = elements[0].index;
                            const empId = kpiData[index].id;
                            filterBoardByEmployee(empId);
                        }
                    },
                    onHover: (event, elements) => {
                        event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            max: 100,
                            ticks: {
                                stepSize: 10
                            },
                            grid: {
                                borderDash: [5, 5],
                                color: '#e2e8f0'
                            }
                        },
                        x: {
                            grid: {
                                display: false
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: false
                        }
                    }
                }
            });
        }

        function filterBoardByEmployee(empId) {
            closeKPIModal();
            document.getElementById('filterEmployee').value = empId;
            handleEmployeeChange(); // This will update currentSelectedUserId and call renderKanbanBoard
        }

        function exportToCSV() {
            const headers = [
                "ID", "ชื่องาน", "ผู้รับผิดชอบ", "ประเภท", "สถานะ",
                "ผู้มอบหมาย", "วันที่รับงาน", "วันครบกำหนด", "ระยะเวลาดำเนินการ",
                "ระบบงาน (Development Type)", "ประเภทงาน", "วันที่เสร็จสิ้น",
                "หัวข้อการประเมินหลัก", "หัวข้อการประเมิน (ย่อย)"
            ];

            const formatExportDateDMY = (dateStr) => {
                if (!dateStr) return '';
                const datePart = String(dateStr).split('T')[0].split(' ')[0];
                const parts = datePart.split('-');
                if (parts.length === 3) {
                    return `${parts[2]}/${parts[1]}/${parts[0]}`;
                }
                return datePart;
            };

            const rows = allTasks.map(t => {
                const assignees = (t.user_ids || []).map(id => employees.find(e => String(e.id) === String(id))).filter(Boolean);
                const empName = assignees.map(a => a.name).join(', ');
                const exportDuration = (t.duration === "0 นาที" && t.start_date && t.end_date) ? calculateDuration(t.start_date, t.end_date) : t.duration;
                return [
                    t.id,
                    t.title || '',
                    empName,
                    t.type || '',
                    t.status || '',
                    t.assigned_by || '',
                    formatExportDateDMY(t.received_date),
                    formatExportDateDMY(t.due_date),
                    exportDuration || '-',
                    t.development_type || '',
                    t.category || '',
                    formatExportDateDMY(t.end_date),
                    t.main_eval_topic || '',
                    t.sub_eval_topic || ''
                ];
            });

            if (typeof XLSX !== 'undefined') {
                const worksheet = XLSX.utils.aoa_to_sheet([headers, ...rows]);
                worksheet['!cols'] = [
                    { wch: 10 }, { wch: 35 }, { wch: 25 }, { wch: 12 }, { wch: 18 },
                    { wch: 20 }, { wch: 14 }, { wch: 14 }, { wch: 18 }, { wch: 26 },
                    { wch: 14 }, { wch: 18 }, { wch: 28 }, { wch: 35 }
                ];
                const workbook = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(workbook, worksheet, "Workload");
                XLSX.writeFile(workbook, "workload_export.xlsx");
                return;
            }

            let csvContent = "\uFEFF" + headers.join(",") + "\r\n";
            const csvCell = value => `"${String(value ?? '').replace(/"/g, '""')}"`;
            rows.forEach(row => {
                csvContent += row.map(csvCell).join(',') + "\r\n";
            });
            const encodedUri = "data:text/csv;charset=utf-8," + encodeURIComponent(csvContent);
            const link = document.createElement("a");
            link.setAttribute("href", encodedUri);
            link.setAttribute("download", "workload_export.csv");
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Initialize board
        renderKanbanBoard();

        const subTopicsData = {
            "1. การพัฒนาระบบสารสนเทศ": [
                "1.1 สนับสนุนระบบสารสนเทศ ด้านบริการสุขภาพ",
                "1.2 สนับสนุนระบบสารสนเทศ ด้านการศึกษา หรือ ด้านวิจัย",
                "1.3 สนับสนุนระบบสารสนเทศ ด้านสนับสนุนการดำเนินงานภายในคณะแพทยศาสตร์",
                "1.4 สนับสนุนระบบสารสนเทศ ด้าน HR Information System"
            ],
            "2. การให้บริการและปรึกษาด้านไอที": [
                "2.1 การบริการข้อมูลสารสนเทศและสถิติจากฐานข้อมูล",
                "2.2 การบริการแก้ไขปัญหาการใช้งานระบบสารสนเทศ",
                "2.3 การให้คำปรึกษาและแนะนำการใช้งานระบบสารสนเทศ",
                "2.4 การให้บริการให้คําปรึกษาและบํารุงรักษาคอมพิวเตอร์",
                "2.5 การบริการและสนับสนุนอุปกรณ์ด้านเทคโนโลยีสารสนเทศ"
            ],
            "3. การจัดการฐานข้อมูลแฟ้มมาตรฐานการเรียกเก็บลูกหนี้ค่ารักษาพยาบาล": [
                "3.1 การจัดการฐานข้อมูลแฟ้มมาตรฐานเพื่อการเบิกจ่าย",
                "3.2 การประมวลผลและสร้างแฟ้มมาตรฐาน"
            ],
            "4. การจัดการความมั่นคงปลอดภัยเทคโนโลยีสารสนเทศ": [
                "4.1 การบริหารจัดการบัญชีผู้ใช้งานและสิทธิ์การเข้าถึงระบบเครือข่าย",
                "4.2 การบริหารจัดการบัญชีผู้ใช้งานและสิทธิ์การเข้าถึงระบบสารสนเทศโรงพยาบาล",
                "4.3 การกำหนดนโยบาย มาตรฐาน และมาตรการรักษาความมั่นคงปลอดภัยสารสนเทศ",
                "4.4 การตรวจสอบและเฝ้าระวังความมั่นคงปลอดภัยของระบบสารสนเทศและเครือข่าย",
                "4.5 การป้องกันและตรวจจับภัยคุกคามทางไซเบอร์",
                "4.6 การบริหารจัดการและป้องกันภัยพิบัติฉุกเฉิน",
                "4.7 การให้ความรู้ด้าน Cybersecurity"
            ],
            "5. การดูแลและบำรุงรักษาระบบโครงสร้างพื้นฐานด้านเทคโนโลยีสารสนเทศ": [
                "5.1 การดูแลและบํารุงรักษาระบบสารสนเทศโรงพยาบาล",
                "5.2 การดูแลและบํารุงรักษาระบบสารสนเทศภายในคณะแพทยศาสตร์",
                "5.3 การดูแลและบํารุงรักษาระบบ IP Phone (VoIP)",
                "5.4 การดูแลและบํารุงรักษาห้อง Data Center",
                "5.5 การดูแลและบำรุงรักษาระบบเครือข่ายคอมพิวเตอร์",
                "5.6 การตรวจสอบและเฝ้าระวังประสิทธิภาพของระบบ"
            ],
            "6. การจัดซื้อจัดจ้างและบริหารสัญญาด้านเทคโนโลยีสารสนเทศ": [
                "6.1 การวางแผนและการกำหนดคุณลักษณะเฉพาะ",
                "6.2 กระบวนการจัดซื้อจัดจ้าง",
                "6.3 การบริหารสัญญาและการรับประกัน"
            ]
        };

        function updateSubEvalTopics(selectedValue) {
            const mainSelect = document.getElementById('mainEvalTopic');
            const subSelect = document.getElementById('subEvalTopic');
            if (!mainSelect || !subSelect) return;
            const val = mainSelect.value;
            
            subSelect.innerHTML = '<option value="">-- เลือกหัวข้อการประเมินย่อย --</option>';
            if (val && subTopicsData[val]) {
                subTopicsData[val].forEach(topic => {
                    const opt = document.createElement('option');
                    opt.value = topic;
                    opt.textContent = topic;
                    subSelect.appendChild(opt);
                });
            }
            if (selectedValue && typeof selectedValue === 'string') {
                subSelect.value = selectedValue;
            }
        }
        function updateFilterSubEvalTopics() {
            const mainSelect = document.getElementById('filterMainEval');
            const subSelect = document.getElementById('filterSubEval');
            if (!mainSelect || !subSelect) return;
            const val = mainSelect.value;
            
            subSelect.innerHTML = '<option value="all">-- ทุกหัวข้อย่อย --</option>';
            if (val && val !== 'all' && subTopicsData[val]) {
                subTopicsData[val].forEach(topic => {
                    const opt = document.createElement('option');
                    opt.value = topic;
                    opt.textContent = topic;
                    subSelect.appendChild(opt);
                });
            }
        }
    </script>

    <!-- Notification Modal -->
    <div class="modal-overlay" id="notificationModal" style="z-index: 9999;">
        <div class="modal-container" style="max-width: 600px;">
            <div class="modal-header">
                <h3><i class="fa-solid" style="color: #f59e0b; margin-right: 8px;"></i>แจ้งเตือนงานของคุณ</h3>
                <button class="close-modal" onclick="document.getElementById('notificationModal').classList.remove('active')"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div class="modal-body" style="max-height: 60vh; overflow-y: auto; padding: 20px;">
                <div id="notificationContent"></div>
            </div>
            <div class="modal-footer" style="padding: 15px 24px; text-align: right;">
                <button class="btn-primary" style="padding: 8px 16px;" onclick="document.getElementById('notificationModal').classList.remove('active')">รับทราบ</button>
            </div>
        </div>
    </div>

</body>

</html>
